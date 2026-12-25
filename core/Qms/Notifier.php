<?php
declare(strict_types=1);

namespace Biolab\Core\Qms;

use QMS\DOC\Revision;
use QMS\LOG\Notification;
use QMS\REC\FormRecord;
use QMS\SIGN\SignStep;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Anlık bildirim (qms_notification): kullanıcıyı ilgilendiren olay uygulama içinde, sayfa yenilemeden bildirilir.
 * Kabuk (index.html, js/app.js) api/qms-notify.php'yi 15 sn'de bir yoklar; zil, rozet, açılır liste ve toast gösterir.
 *
 * Kullanım (ekran php'sinde, olayın kendisiyle aynı transaction'da, flush'tan sonra; kayıt geri alınırsa bildirim de gider):
 *   $db->wrapInTransaction(function () use ($db, $rev) {
 *       ... $db->flush();
 *       AuditLogger::log(...);
 *       (new Notifier($db))->revisionSubmitted($rev);
 *   });
 * Bildirim işin kendisini asla bozmaz: yazılamazsa error_log'a düşer, işlem sürer. Bu yüzden ORM (persist/flush)
 * değil DBAL insert kullanılır: başarısız flush EntityManager'ı kapatır ve imza / yükleme transaction'ını da düşürürdü.
 * İşlemi yapan kişiye (oturumdaki kullanıcı) kendi olayı bildirilmez.
 *
 * Tekrar engeli: aynı olay + kayıt (ENTITY_NAME + ENTITY_ID) + alıcı bir kez yazılır (önce bakılır; aynı anda yazan iki
 * isteğe karşı UQ_qms_notification_EVENT). Yeni imza turu yeni imza adımları açtığı için tur başına yeniden bildirilir.
 *
 * Kanallar: şimdilik yalnızca uygulama içi (CHANNEL_APP). E-posta (CHANNEL_EMAIL) için yer hazır: config.php'de qms_mail
 * ayarı varsa ACTION ve WARNING bildirimleri EMAIL_STATUS = PENDING yazılır (kuyruk işi gönderip SENT / FAILED yapacak),
 * yoksa NONE. INFO bildirimleri e-postaya gitmez.
 *
 * Olay kataloğu:
 *   EVENT_CODE       | Önem    | Alıcı                                         | Kayıt (ENTITY)          | Ekran (LINK_FORM)   | Tetikleyen
 *   -----------------+---------+-----------------------------------------------+-------------------------+---------------------+------------------------------
 *   SIGN_PENDING     | ACTION  | sırası gelen imza adımının kişisi             | qms_sign_step / adım    | QMS_SIGN            | qmsDocument setUpload (ilk adım),
 *                    |         |                                               |                         |                     | qmsSign setSign (sıradaki adım)
 *   DOC_EFFECTIVE    | INFO    | revizyonu yükleyen                            | qms_revision / revizyon | QMS_DOCUMENT        | qmsSign setSign (son imza)
 *   DOC_PUBLISHED    | INFO    | dağıtımdakiler (tipte okuma onayı yoksa)      | qms_revision / revizyon | QMS_MY_DOCS         | qmsSign setSign (son imza),
 *                    |         |                                               |                         |                     | qmsDocument setUpload (e-imzasız tip)
 *   DOC_READ_ACK     | ACTION  | dağıtımdakiler (tipte okuma onayı varsa);     | qms_revision / revizyon | QMS_MY_DOCS         | aynı; onay verilince okundu olur
 *                    |         | sonradan dağıtıma girenler (readAckAssigned)  |                         |                     | (qmsMyDocs setReadAck → readAckDone);
 *                    |         |                                               |                         |                     | ReadAckTasks::sync (sonradan girenler)
 *   ACK_REMINDER     | ACTION  | onayı bekleyen kişi, termine 2 gün kala       | qms_read_ack_task / görev | QMS_MY_DOCS       | qms-read-ack-job.php (runReminders)
 *   ACK_OVERDUE      | WARNING | onayı bekleyen kişi, termin geçince           | qms_read_ack_task / görev | QMS_MY_DOCS       | aynı
 *   ACK_OVERDUE_DIGEST| WARNING| kalite rolündekiler: o gün gecikmeye düşenler | qms_read_ack_digest / YYYYMMDD | QMS_MY_DOCS  | aynı (günde bir özet)
 *   SIGN_REJECTED    | WARNING | yükleyen (QMS_DOCUMENT) ve turda önceden      | qms_sign_step / reddeden| QMS_DOCUMENT /      | qmsSign setReject
 *                    |         | imzalamış olanlar (QMS_SIGN), gerekçeyle      | adım                    | QMS_SIGN            |
 *   FORM_RECORD      | INFO    | kalite rolündekiler (QMS_QUALITY, şirkette)   | qms_form_record / kayıt | QMS_RECORD          | qmsRecord setRecord, setUpload
 * Dağıtımdakiler ReadAckReport::recipients ile bulunur (DocumentAccess kurallarının ters yönü); imza turunda imzalamış
 * olanlar düşülür (imzacıdan okuma onayı beklenmez). LINK_PARAMS: revisionId, documentId, stepId, recordId (olaya göre).
 */
final class Notifier
{
    public const CHANNEL_APP   = 'APP';
    public const CHANNEL_EMAIL = 'EMAIL';

    public const EV_SIGN_PENDING  = 'SIGN_PENDING';
    public const EV_DOC_EFFECTIVE = 'DOC_EFFECTIVE';
    public const EV_DOC_PUBLISHED = 'DOC_PUBLISHED';
    public const EV_DOC_READ_ACK  = 'DOC_READ_ACK';
    public const EV_SIGN_REJECTED = 'SIGN_REJECTED';
    public const EV_FORM_RECORD   = 'FORM_RECORD';
    public const EV_ACK_REMINDER  = 'ACK_REMINDER';
    public const EV_ACK_OVERDUE   = 'ACK_OVERDUE';
    public const EV_ACK_OVERDUE_DIGEST = 'ACK_OVERDUE_DIGEST';

    public const QUALITY_ROLE = 'QMS_QUALITY';

    // E-postaya gidecek önemler (kanal açıksa)
    private const EMAIL_SEVERITIES = [Notification::SEV_ACTION, Notification::SEV_WARNING];

    private const ROLE_LABELS = ['PREPARED' => 'Hazırlayan', 'CHECKED' => 'Kontrol eden', 'APPROVED' => 'Onaylayan'];

    // SQL Server istek başına 2100 parametre alır; IN listesi parçalanır
    private const IN_CHUNK = 1000;

    private static ?bool $mailEnabled = null;

    public function __construct(private EntityManagerInterface $em) {}

    /**
     * Bildirimi alıcılara yazar. Yazılan bildirim sayısını döndürür (tekrarlar ve hata durumunda yazılmayanlar sayılmaz).
     * $entityName + $entityId verilirse aynı olay + kayıt + alıcı ikinci kez yazılmaz.
     *
     * @param list<int>            $userIds alıcılar
     * @param array<string, mixed> $params  ekrana giden parametreler (LINK_PARAMS, JSON)
     */
    public function notify(
        int $companyId,
        array $userIds,
        string $eventCode,
        string $title,
        ?string $body = null,
        ?string $linkForm = null,
        array $params = [],
        string $severity = Notification::SEV_INFO,
        ?string $entityName = null,
        ?int $entityId = null,
    ): int {
        $actor = self::actorId();
        $userIds = array_values(array_filter(array_unique(array_map('intval', $userIds)), fn (int $u) => $u > 0 && $u !== $actor));
        if (!$userIds || $companyId <= 0) {
            return 0;
        }
        try {
            $conn = $this->em->getConnection();
            if ($entityName !== null && $entityId !== null) {
                $done = [];
                foreach (array_chunk($userIds, self::IN_CHUNK) as $chunk) {
                    foreach ($conn->fetchFirstColumn(
                        'SELECT USER_ID FROM qms_notification WHERE EVENT_CODE = ? AND ENTITY_NAME = ? AND ENTITY_ID = ? AND USER_ID IN (?)',
                        [$eventCode, $entityName, $entityId, $chunk],
                        [ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER, ArrayParameterType::INTEGER],
                    ) as $u) {
                        $done[(int) $u] = true;
                    }
                }
                $userIds = array_values(array_filter($userIds, fn (int $u) => !isset($done[$u])));
            }

            $now = new \DateTimeImmutable();
            $json = $params ? json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
            $row = [
                'COMPANY_ID'   => $companyId,
                'EVENT_CODE'   => $eventCode,
                'ENTITY_NAME'  => $entityName,
                'ENTITY_ID'    => $entityId,
                'TITLE'        => mb_substr($title, 0, Notification::TITLE_MAX),
                'BODY'         => $body !== null && $body !== '' ? mb_substr($body, 0, Notification::BODY_MAX) : null,
                'LINK_FORM'    => $linkForm,
                'LINK_PARAMS'  => $json !== null && strlen($json) <= Notification::PARAMS_MAX ? $json : null,
                'SEVERITY'     => $severity,
                'EMAIL_STATUS' => $this->emailStatus($severity),
                'C_AT'         => $now,
                'C_BY'         => $actor,
            ];
            $types = ['C_AT' => Types::DATETIME_IMMUTABLE];

            $written = 0;
            foreach ($userIds as $userId) {
                try {
                    $conn->insert('qms_notification', $row + ['USER_ID' => $userId], $types);
                    $written++;
                } catch (UniqueConstraintViolationException) {
                    // aynı anda başka istek yazdı
                }
            }
            return $written;
        } catch (\Throwable $e) {
            error_log('[QMS notify] ' . $eventCode . ' ' . $e);
            return 0;
        }
    }

    // ── Olaylar ──────────────────────────────────────────────────────────────────────────────────────────────

    /** Revizyon imzaya gitti (yükleme ya da düzeltme): güncel turda sırası gelmiş adımın kişisine. */
    public function revisionSubmitted(Revision $rev): int
    {
        $step = $this->activeStep($rev);
        return $step !== null ? $this->signPending($step) : 0;
    }

    /** İmza adımı açıldı: adımın kişisine "İmzanızı bekleyen doküman". */
    public function signPending(SignStep $step): int
    {
        $rev = $step->getRevision();
        return $this->notify(
            self::companyOf($rev),
            [(int) $step->getUser()->getUserId()],
            self::EV_SIGN_PENDING,
            'İmzanızı bekleyen doküman',
            self::docLabel($rev) . ' · ' . (self::ROLE_LABELS[$step->getSignRole()] ?? $step->getSignRole())
                . ' · Yükleyen: ' . $rev->getUploadedBy()->getDisplayName(),
            'QMS_SIGN',
            ['revisionId' => $rev->getRevisionId(), 'stepId' => $step->getSignStepId()],
            Notification::SEV_ACTION,
            'qms_sign_step',
            $step->getSignStepId(),
        );
    }

    /**
     * Revizyon yürürlüğe girdi (son imza ya da e-imzasız tipte yükleme): yükleyene "yürürlüğe girdi", dağıtımdakilere
     * "yayınlandı" (tipte okuma onayı varsa "okuyup onaylayın", ACTION). İşlemi yapan ve turda imzalamış olanlar dağıtım
     * bildirimini almaz.
     */
    public function revisionEffective(Revision $rev): int
    {
        $companyId = self::companyOf($rev);
        $doc = $rev->getDocument();
        $label = self::docLabel($rev);
        $written = $this->notify($companyId, [(int) $rev->getUploadedBy()->getUserId()], self::EV_DOC_EFFECTIVE,
            'Dokümanınız yürürlüğe girdi', $label, 'QMS_DOCUMENT',
            ['revisionId' => $rev->getRevisionId(), 'documentId' => $doc->getDocumentId()],
            Notification::SEV_INFO, 'qms_revision', $rev->getRevisionId());

        $report = new ReadAckReport($this->em);
        $revisionId = (int) $rev->getRevisionId();
        $signers = $report->signers([$revisionId])[$revisionId] ?? [];
        $recipients = array_values(array_filter($this->distributionUsers($companyId, $revisionId), fn (int $u) => !isset($signers[$u])));
        if (!$recipients) {
            return $written;
        }
        $isRevision = (int) $this->em->createQuery("
            SELECT COUNT(r.revisionId) FROM QMS\DOC\Revision r
             WHERE r.document = :DOC AND r.revisionId <> :REV AND r.revStatus IN ('EFFECTIVE', 'OBSOLETE') AND r.recordFl > 0")
            ->setParameters(['DOC' => $doc, 'REV' => $revisionId])->getSingleScalarResult() > 0;
        $params = ['revisionId' => $revisionId, 'documentId' => $doc->getDocumentId()];
        if ($doc->getDocType()->requiresReadAck()) {
            // Kişi bazlı onay görevleri (termin, hatırlatma) yayınla birlikte açılır; bildirim aşağıda bir kez gider.
            // Açılamazsa yayın sürer, günlük iş (qms-read-ack-job.php) görevleri açar.
            try {
                (new ReadAckTasks($this->em))->sync($companyId, [$revisionId], false);
            } catch (\Throwable $e) {
                error_log('[QMS notify] read ack tasks ' . $e);
            }
            return $written + $this->notify($companyId, $recipients, self::EV_DOC_READ_ACK,
                ($isRevision ? 'Revizyon yayınlandı' : 'Yeni doküman yayınlandı') . ': okuyup onaylayın',
                $label . ' · Termin: ' . $this->dueText($rev, $rev->getEffectiveDate() ?? new \DateTimeImmutable('today'))
                    . ($isRevision ? ' · Değişiklik: ' . $rev->getChangeReason() : ''),
                'QMS_MY_DOCS', $params, Notification::SEV_ACTION, 'qms_revision', $revisionId);
        }
        return $written + $this->notify($companyId, $recipients, self::EV_DOC_PUBLISHED,
            $isRevision ? 'Revizyon yayınlandı' : 'Yeni doküman yayınlandı',
            $label . ($isRevision ? ' · Değişiklik: ' . $rev->getChangeReason() : ''),
            'QMS_MY_DOCS', $params, Notification::SEV_INFO, 'qms_revision', $revisionId);
    }

    /** İmza reddedildi: yükleyene ve turda önceden imzalamış olanlara, red gerekçesiyle. */
    public function revisionRejected(SignStep $rejected, string $note): int
    {
        $rev = $rejected->getRevision();
        $companyId = self::companyOf($rev);
        $title = 'Doküman reddedildi: ' . ($rev->getDocument()->getDocCode() ?? $rev->getDocument()->getDocTitle());
        $body = self::docLabel($rev) . ' · ' . $rejected->getUser()->getDisplayName()
              . ' (' . (self::ROLE_LABELS[$rejected->getSignRole()] ?? $rejected->getSignRole()) . ') · Gerekçe: ' . $note;
        $params = ['revisionId' => $rev->getRevisionId(), 'documentId' => $rev->getDocument()->getDocumentId(), 'stepId' => $rejected->getSignStepId()];

        $uploaderId = (int) $rev->getUploadedBy()->getUserId();
        $signed = array_values(array_filter(array_map('intval', $this->em->createQuery("
            SELECT IDENTITY(s.user) FROM QMS\SIGN\SignStep s
             WHERE s.revision = :REV AND s.signRound = :ROUND AND s.stepStatus = :SIGNED AND s.recordFl > 0")
            ->setParameters(['REV' => $rev, 'ROUND' => $rejected->getSignRound(), 'SIGNED' => SignStep::SIGNED])
            ->getSingleColumnResult()), fn (int $u) => $u !== $uploaderId));

        return $this->notify($companyId, [$uploaderId], self::EV_SIGN_REJECTED, $title, $body, 'QMS_DOCUMENT', $params,
                   Notification::SEV_WARNING, 'qms_sign_step', $rejected->getSignStepId())
             + $this->notify($companyId, $signed, self::EV_SIGN_REJECTED, $title, $body, 'QMS_SIGN', $params,
                   Notification::SEV_WARNING, 'qms_sign_step', $rejected->getSignStepId());
    }

    /** Yeni form kaydı: kalite rolündekilere "Yeni form kaydı: FRxx · kişi · birim". */
    public function formRecordCreated(FormRecord $record): int
    {
        $doc = $record->getDocument();
        $companyId = (int) $doc->getCompany()?->getCompanyId();
        $user = $record->getUser();
        $units = $this->em->createQuery("
            SELECT DISTINCT dp.departmentName FROM QMS\ORG\UserAssignment a JOIN a.department dp
             WHERE a.user = :USER AND IDENTITY(a.company) = :COMPANY_ID AND a.activeFl = 'Y' AND a.recordFl > 0
               AND a.validFrom <= :TODAY AND (a.validTo IS NULL OR a.validTo > :TODAY)")
            ->setParameter('USER', $user)->setParameter('COMPANY_ID', $companyId)
            ->setParameter('TODAY', new \DateTimeImmutable('today'), 'date_immutable')
            ->getSingleColumnResult();
        $code = trim(($doc->getDocCode() ?? $doc->getDocTitle()) . ($doc->getVariantName() !== '' ? ' (' . $doc->getVariantName() . ')' : ''));
        $title = 'Yeni form kaydı: ' . implode(' · ', array_filter([$code, $user->getDisplayName(), implode(', ', $units)], fn ($v) => $v !== ''));
        $body = $doc->getDocTitle() . ' · Rev.' . $record->getRevision()->getRevisionLabel()
              . ($record->getRecordTitle() ? ' · ' . $record->getRecordTitle() : '')
              . ($record->getFillMethod() === FormRecord::FILL_UPLOAD ? ' · tarama yüklendi' : '');

        return $this->notify($companyId, $this->usersWithRole($companyId, self::QUALITY_ROLE), self::EV_FORM_RECORD, $title, $body,
            'QMS_RECORD', ['documentId' => $doc->getDocumentId(), 'recordId' => $record->getFormRecordId()],
            Notification::SEV_INFO, 'qms_form_record', $record->getFormRecordId());
    }

    /**
     * Okuma onayı verildi: kullanıcının bu revizyona ait "okuyup onaylayın" bildirimi ve görevinin hatırlatma / gecikme
     * bildirimleri okundu olur.
     */
    public function readAckDone(int $userId, int $revisionId): void
    {
        try {
            $now = new \DateTimeImmutable();
            $conn = $this->em->getConnection();
            $conn->executeStatement(
                'UPDATE qms_notification SET READ_AT = ?, U_AT = ?, U_BY = ?
                  WHERE USER_ID = ? AND EVENT_CODE = ? AND ENTITY_NAME = ? AND ENTITY_ID = ? AND READ_AT IS NULL',
                [$now, $now, $userId, $userId, self::EV_DOC_READ_ACK, 'qms_revision', $revisionId],
                [Types::DATETIME_IMMUTABLE, Types::DATETIME_IMMUTABLE, ParameterType::INTEGER, ParameterType::INTEGER,
                 ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER],
            );
            $conn->executeStatement(
                'UPDATE n SET READ_AT = ?, U_AT = ?, U_BY = ?
                   FROM qms_notification n JOIN qms_read_ack_task t ON t.READ_ACK_TASK_ID = n.ENTITY_ID
                  WHERE n.USER_ID = ? AND n.ENTITY_NAME = ? AND n.EVENT_CODE IN (?, ?) AND n.READ_AT IS NULL
                    AND t.REVISION_ID = ? AND t.USER_ID = ?',
                [$now, $now, $userId, $userId, 'qms_read_ack_task', self::EV_ACK_REMINDER, self::EV_ACK_OVERDUE, $revisionId, $userId],
                [Types::DATETIME_IMMUTABLE, Types::DATETIME_IMMUTABLE, ParameterType::INTEGER, ParameterType::INTEGER,
                 ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER, ParameterType::INTEGER],
            );
        } catch (\Throwable $e) {
            error_log('[QMS notify] readAckDone ' . $e);
        }
    }

    /**
     * Sonradan dağıtıma girenler (yeni işe başlayan, görevi değişen, yayın sonrası eklenen hedef): "okuyup onaylayın".
     * Aynı revizyon için daha önce aynı bildirimi almış kişiye yeniden gitmez (tekrar engeli).
     *
     * @param list<int> $userIds
     */
    public function readAckAssigned(Revision $rev, array $userIds): int
    {
        return $this->notify(self::companyOf($rev), $userIds, self::EV_DOC_READ_ACK,
            'Size dağıtılan doküman: okuyup onaylayın',
            self::docLabel($rev) . ' · Termin: ' . $this->dueText($rev, new \DateTimeImmutable('today')),
            'QMS_MY_DOCS', ['revisionId' => $rev->getRevisionId(), 'documentId' => $rev->getDocument()->getDocumentId()],
            Notification::SEV_ACTION, 'qms_revision', $rev->getRevisionId());
    }

    /** Termine REMIND_DAYS_BEFORE gün kala kişiye hatırlatma. */
    public function readAckReminder(Revision $rev, int $userId, int $taskId, \DateTimeImmutable $due): int
    {
        return $this->notify(self::companyOf($rev), [$userId], self::EV_ACK_REMINDER,
            'Okuma onayı termini yaklaşıyor: ' . ($rev->getDocument()->getDocCode() ?? $rev->getDocument()->getDocTitle()),
            self::docLabel($rev) . ' · Termin: ' . $due->format('d.m.Y'),
            'QMS_MY_DOCS', ['revisionId' => $rev->getRevisionId(), 'documentId' => $rev->getDocument()->getDocumentId()],
            Notification::SEV_ACTION, 'qms_read_ack_task', $taskId);
    }

    /** Termin geçti: kişiye gecikme bildirimi. */
    public function readAckOverdue(Revision $rev, int $userId, int $taskId, \DateTimeImmutable $due): int
    {
        return $this->notify(self::companyOf($rev), [$userId], self::EV_ACK_OVERDUE,
            'Okuma onayınız gecikti: ' . ($rev->getDocument()->getDocCode() ?? $rev->getDocument()->getDocTitle()),
            self::docLabel($rev) . ' · Termin: ' . $due->format('d.m.Y') . ' · Belgeyi açıp "Okudum, anladım" ile onaylayın.',
            'QMS_MY_DOCS', ['revisionId' => $rev->getRevisionId(), 'documentId' => $rev->getDocument()->getDocumentId()],
            Notification::SEV_WARNING, 'qms_read_ack_task', $taskId);
    }

    /**
     * Gecikmeye düşen onaylar: kalite rolündekilere günde bir özet ("FR06 · Ad Soyad" satırları).
     *
     * @param list<array{id:int, userId:int, rev:Revision}> $items
     */
    public function readAckOverdueDigest(int $companyId, array $items, \DateTimeImmutable $today): int
    {
        $quality = $this->usersWithRole($companyId, self::QUALITY_ROLE);
        if (!$items || !$quality) {
            return 0;
        }
        $names = [];
        foreach (array_chunk(array_values(array_unique(array_column($items, 'userId'))), self::IN_CHUNK) as $ids) {
            foreach ($this->em->createQuery("SELECT u.userId, u.fullName FROM QMS\MNG\AppUser u WHERE u.userId IN (:IDS)")
                ->setParameter('IDS', $ids)->getArrayResult() as $u) {
                $names[(int) $u['userId']] = $u['fullName'];
            }
        }
        $docs = [];
        $lines = [];
        foreach ($items as $x) {
            $doc = $x['rev']->getDocument();
            $docs[$doc->getDocumentId()] = true;
            $lines[] = ($doc->getDocCode() ?? $doc->getDocTitle()) . ' · ' . ($names[$x['userId']] ?? '#' . $x['userId']);
        }
        $people = count(array_unique(array_column($items, 'userId')));
        return $this->notify($companyId, $quality, self::EV_ACK_OVERDUE_DIGEST,
            sprintf('Okuma onayı gecikenler: %d kişi, %d doküman', $people, count($docs)),
            implode("\n", $lines), 'QMS_MY_DOCS', [], Notification::SEV_WARNING,
            'qms_read_ack_digest', (int) $today->format('Ymd'));
    }

    // Kişinin bugün dağıtıma girdiği varsayımıyla termin (tipteki gün)
    private function dueText(Revision $rev, \DateTimeImmutable $from): string
    {
        return ReadAckReport::dueDate($from, $rev->getDocument()->getDocType()->getAckDays())->format('d.m.Y');
    }

    // ── Alıcı çözümleyiciler ─────────────────────────────────────────────────────────────────────────────────

    /**
     * Şirkette bu role sahip etkin kullanıcılar (rol, kullanıcı-rol ve kullanıcı etkin; kullanıcı şirkete bağlı).
     *
     * @return list<int>
     */
    public function usersWithRole(int $companyId, string $roleCode): array
    {
        return array_values(array_unique(array_map('intval', $this->em->createQuery("
            SELECT DISTINCT IDENTITY(ur.user)
              FROM QMS\MNG\UserRole ur
              JOIN ur.role r
              JOIN ur.user u
             WHERE IDENTITY(ur.company) = :COMPANY_ID AND r.roleCode = :ROLE_CODE
               AND ur.activeFl = 'Y' AND ur.recordFl > 0
               AND r.activeFl = 'Y'  AND r.recordFl > 0
               AND u.activeFl = 'Y'  AND u.recordFl > 0
               AND EXISTS (SELECT 1 FROM QMS\MNG\UserCompany uc
                            WHERE uc.user = u AND IDENTITY(uc.company) = :COMPANY_ID AND uc.activeFl = 'Y' AND uc.recordFl > 0)")
            ->setParameters(['COMPANY_ID' => $companyId, 'ROLE_CODE' => $roleCode])->getSingleColumnResult())));
    }

    /**
     * Revizyonun dağıtımındaki kullanıcılar (ReadAckReport::recipients; DocumentAccess kuralları).
     *
     * @return list<int>
     */
    public function distributionUsers(int $companyId, int $revisionId): array
    {
        return (new ReadAckReport($this->em))->recipients($companyId, [$revisionId])[$revisionId] ?? [];
    }

    /** Revizyonun güncel imza turunda sırası gelmiş (ACTIVE) adım; yoksa null. */
    public function activeStep(Revision $rev): ?SignStep
    {
        return $this->em->getRepository(SignStep::class)->findOneBy(
            ['revision' => $rev, 'signRound' => $rev->getSignRound(), 'stepStatus' => SignStep::ACTIVE, 'recordFl' => 1],
            ['stepOrder' => 'ASC'],
        );
    }

    // ── Gelen kutusu (api/qms-notify.php) ───────────────────────────────────────────────────────────────────

    public function unreadCount(int $userId, int $companyId): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM qms_notification WHERE USER_ID = ? AND COMPANY_ID = ? AND READ_AT IS NULL AND RECORD_FL > 0",
            [$userId, $companyId]);
    }

    public function lastId(int $userId, int $companyId): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            "SELECT MAX(NOTIFICATION_ID) FROM qms_notification WHERE USER_ID = ? AND COMPANY_ID = ? AND RECORD_FL > 0",
            [$userId, $companyId]);
    }

    /**
     * Kullanıcının bildirimleri, en yeni önce. $sinceId verilirse yalnızca ondan yeniler.
     *
     * @return list<array{id:int, event:string, title:string, body:?string, linkForm:?string, params:array<string,mixed>,
     *                    severity:string, read:bool, at:string}>
     */
    public function inbox(int $userId, int $companyId, int $limit, ?int $sinceId = null): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT TOP (' . max(1, min(200, $limit)) . ') NOTIFICATION_ID, EVENT_CODE, TITLE, BODY, LINK_FORM, LINK_PARAMS, SEVERITY, READ_AT, C_AT
               FROM qms_notification
              WHERE USER_ID = ? AND COMPANY_ID = ? AND RECORD_FL > 0' . ($sinceId !== null ? ' AND NOTIFICATION_ID > ?' : '') . '
              ORDER BY NOTIFICATION_ID DESC',
            $sinceId !== null ? [$userId, $companyId, $sinceId] : [$userId, $companyId]);
        return array_map(fn (array $r) => [
            'id'       => (int) $r['NOTIFICATION_ID'],
            'event'    => (string) $r['EVENT_CODE'],
            'title'    => (string) $r['TITLE'],
            'body'     => $r['BODY'],
            'linkForm' => $r['LINK_FORM'],
            'params'   => $r['LINK_PARAMS'] ? (json_decode((string) $r['LINK_PARAMS'], true) ?: []) : [],
            'severity' => (string) $r['SEVERITY'],
            'read'     => $r['READ_AT'] !== null,
            'at'       => $r['C_AT'] !== null ? (new \DateTimeImmutable((string) $r['C_AT']))->format('d.m.Y H:i') : '',
        ], $rows);
    }

    /** Okundu say: tek bildirim ($id) ya da hepsi ($id null). Değişen kayıt sayısını döndürür. */
    public function markRead(int $userId, int $companyId, ?int $id): int
    {
        $now = new \DateTimeImmutable();
        return (int) $this->em->getConnection()->executeStatement(
            'UPDATE qms_notification SET READ_AT = ?, U_AT = ?, U_BY = ?
              WHERE USER_ID = ? AND COMPANY_ID = ? AND READ_AT IS NULL AND RECORD_FL > 0' . ($id !== null ? ' AND NOTIFICATION_ID = ?' : ''),
            array_merge([$now, $now, $userId, $userId, $companyId], $id !== null ? [$id] : []),
            [Types::DATETIME_IMMUTABLE, Types::DATETIME_IMMUTABLE]);
    }

    /**
     * Bir ekran kaydına (LINK_FORM + LINK_PARAMS) bağlı bütün okunmamış bildirimleri herkes için okundu sayar (kayıt kapanınca / geçersiz sayılınca
     * zil sayısı şişmesin). Dönen: değişen bildirim sayısı. Hata bildirimi etkilemez.
     *
     * @param array<string,mixed> $params bildirimin LINK_PARAMS değeriyle birebir aynı (ör. ['ncId' => 5])
     */
    public function readLinked(int $companyId, string $linkForm, array $params): int
    {
        try {
            $now = new \DateTimeImmutable();
            return (int) $this->em->getConnection()->executeStatement(
                'UPDATE qms_notification SET READ_AT = ?, U_AT = ?
                  WHERE COMPANY_ID = ? AND LINK_FORM = ? AND LINK_PARAMS = ? AND READ_AT IS NULL AND RECORD_FL > 0',
                [$now, $now, $companyId, $linkForm, json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
                [Types::DATETIME_IMMUTABLE, Types::DATETIME_IMMUTABLE]);
        } catch (\Throwable $e) {
            error_log('[QMS notify] readLinked ' . $e);
            return 0;
        }
    }

    /** Okunmuş bildirimleri, okunmasının üzerinden $days gün geçince listeden kaldırır (yumuşak silme). Kaldırılan satır sayısını döner. */
    public function purgeRead(int $companyId, int $days = 30): int
    {
        $now = new \DateTimeImmutable();
        return (int) $this->em->getConnection()->executeStatement(
            'UPDATE qms_notification SET RECORD_FL = 0, D_AT = ?
              WHERE COMPANY_ID = ? AND READ_AT IS NOT NULL AND READ_AT < ? AND RECORD_FL > 0',
            [$now, $companyId, $now->modify('-' . $days . ' days')], [Types::DATETIME_IMMUTABLE, Types::INTEGER, Types::DATETIME_IMMUTABLE]);
    }

    // ── Yardımcılar ──────────────────────────────────────────────────────────────────────────────────────────

    // E-posta kanalı: config.php'de qms_mail ayarı varsa ACTION / WARNING kuyruğa (PENDING), yoksa NONE
    private function emailStatus(string $severity): string
    {
        if (self::$mailEnabled === null) {
            $settings = require dirname(__DIR__, 2) . '/config.php';
            self::$mailEnabled = is_array($settings) && !empty($settings['qms_mail']);
        }
        return self::$mailEnabled && in_array($severity, self::EMAIL_SEVERITIES, true)
            ? Notification::EMAIL_PENDING : Notification::EMAIL_NONE;
    }

    // "FR06 (Ankara) · Isı takip formu · Rev.02"
    private static function docLabel(Revision $rev): string
    {
        $doc = $rev->getDocument();
        $code = $doc->getDocCode() !== null
            ? $doc->getDocCode() . ($doc->getVariantName() !== '' ? ' (' . $doc->getVariantName() . ')' : '') . ' · '
            : '';
        return $code . $doc->getDocTitle() . ' · Rev.' . $rev->getRevisionLabel();
    }

    private static function companyOf(Revision $rev): int
    {
        return (int) $rev->getDocument()->getCompany()?->getCompanyId();
    }

    // İşlemi yapan (oturumdaki) kullanıcı; kendi olayı ona bildirilmez
    private static function actorId(): ?int
    {
        return isset($_SESSION['USER_ID']) ? (int) $_SESSION['USER_ID'] : null;
    }
}
