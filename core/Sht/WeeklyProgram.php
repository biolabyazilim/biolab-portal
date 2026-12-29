<?php
declare(strict_types=1);

namespace Biolab\Core\Sht;

use Biolab\Core\Mlyt\XlsxReader;
use BIO\SHT\Personel;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Personelin kendi haftalık çalışma çizelgesi (gün sütunları, saat satırları, firma adları) — her hafta aynı program.
 *
 *   read()      Excel'i okur: görevli personel adı + (gün, başlangıç–bitiş, yazılış) ziyaretleri. Her saat iki yarım saatlik satırdır;
 *               art arda aynı yazılış tek ziyarette birleşir. "Öğle arası" ve boş hücreler alınmaz.
 *   suggest()   Yazılışları firmalarla eşleştirir: önce daha önce yapılmış eşleşme (sht_weekly_alias), sonra personelin kendi
 *               firmaları arasında ad benzerliği. Emin olunmayan yazılışı ekranda kişi seçer; seçim hatırlanır.
 *   apply()     Çizelgeyi kaydeder (geçerlilik başlangıcından itibaren, yeni çizelge yüklenene kadar her hafta) ve görevleri yeniden üretir.
 *   generate()  Tarih aralığı için görev üretir: aralıktaki başlamamış plan / çizelge görevleri silinir, çizelgedekiler yazılır.
 *               Yayın (PlanPublisher) çizelgesi olan personelin plan ziyaretlerini görev yapmaz; o ay için buradan üretir.
 *
 * Başlamış / biten / iptal görevlere, elle açılmış görevlere ve geçmiş günlere dokunulmaz. Değişiklik talebi bağlı görev yerinde kalır.
 */
final class WeeklyProgram
{
    private const DAYS = ['PAZARTESI' => 1, 'SALI' => 2, 'CARSAMBA' => 3, 'PERSEMBE' => 4, 'CUMA' => 5, 'CUMARTESI' => 6, 'PAZAR' => 7];
    /** Ad benzerliğinde sayılmayan sözcükler */
    private const STOP = ['SANAYI', 'TICARET', 'ANONIM', 'SIRKETI', 'LIMITED', 'LTD', 'STI', 'AS', 'A', 'S', 'VE', 'SAN', 'TIC', 'DIS', 'INSAAT',
                          'TURIZM', 'GIDA', 'ITHALAT', 'IHRACAT', 'PAZARLAMA', 'HIZMETLERI', 'ISLETMELERI', 'ISLETMESI', 'TAAHHUT', 'ORGANIZE'];
    /** Ziyaret olmayan yazılışlar (eşleştirme sorulmaz) */
    private const SKIP = ['OGLE ARASI', 'OGLE', 'YEMEK', 'YEMEK ARASI', 'IZIN', 'RAPOR'];

    public function __construct(private EntityManagerInterface $em, private int $companyId)
    {
    }

    // ------------------------------------------------------------------ Excel

    /**
     * @return array{staff: string, visits: list<array{d: int, s: int, e: int, l: string}>}
     */
    public static function read(string $path): array
    {
        $x = new XlsxReader($path);
        $names = $x->sheetNames();
        if ($names === []) { throw new \RuntimeException('Dosyada sayfa yok.'); }
        $data = $x->sheet($names[0]);

        // Gün başlıkları satırı
        $dayCol = [];
        $headRow = null;
        foreach (array_slice($data, 0, 15, true) as $rowNo => $cells) {
            $found = [];
            foreach ($cells as $col => $text) {
                $d = self::DAYS[KatipImport::fold((string) $text)] ?? null;
                if ($d !== null) { $found[$col] = $d; }
            }
            if (count($found) >= 3) { $dayCol = $found; $headRow = $rowNo; break; }
        }
        if ($headRow === null) {
            throw new \RuntimeException('Gün başlıkları (PAZARTESİ, SALI …) bulunamadı. Haftalık çalışma programı dosyasını yükleyin.');
        }

        // Görevli personel: "GÖREVLİ PERSONEL:" hücresinin sağındaki ilk dolu hücre
        $staff = '';
        foreach (array_slice($data, 0, $headRow, true) as $cells) {
            ksort($cells);
            $seen = false;
            foreach ($cells as $text) {
                if ($seen && trim((string) $text) !== '') { $staff = trim((string) $text); break 2; }
                if (str_starts_with(KatipImport::fold((string) $text), 'GOREVLI PERSONEL')) { $seen = true; }
            }
        }

        // Saat satırları: A sütunundaki "08:00 - 09:00" etiketi saatin ilk satırında; saat boyunca satır sayısı kadar eşit dilim
        $timeCol = null;
        $groups = [];   // [['from' => dk, 'to' => dk, 'rows' => [rowNo...]]]
        foreach ($data as $rowNo => $cells) {
            if ($rowNo <= $headRow) { continue; }
            foreach ($cells as $col => $text) {
                if (preg_match('/^\s*(\d{1,2})[:.](\d{2})\s*[-–]\s*(\d{1,2})[:.](\d{2})\s*$/', (string) $text, $m) && ($timeCol === null || $timeCol === $col)) {
                    $timeCol = $col;
                    $groups[] = ['from' => (int) $m[1] * 60 + (int) $m[2], 'to' => (int) $m[3] * 60 + (int) $m[4], 'rows' => [$rowNo]];
                    continue 2;
                }
            }
            if ($groups !== []) { $groups[count($groups) - 1]['rows'][] = $rowNo; }
        }
        if ($groups === []) { throw new \RuntimeException('Saat aralıkları (08:00 - 09:00 gibi) bulunamadı.'); }

        // Dilimler → gün başına art arda aynı yazılış tek ziyaret
        $visits = [];
        $open = [];   // gün → son ziyaret (dizin)
        foreach ($groups as $g) {
            $n = max(1, count($g['rows']));
            $len = ($g['to'] - $g['from']) / $n;
            foreach ($g['rows'] as $i => $rowNo) {
                $s = (int) round($g['from'] + $i * $len);
                $e = (int) round($g['from'] + ($i + 1) * $len);
                foreach ($dayCol as $col => $day) {
                    $label = trim(preg_replace('/\s+/u', ' ', (string) ($data[$rowNo][$col] ?? '')));
                    $key = KatipImport::fold($label);
                    if ($label === '' || in_array($key, self::SKIP, true)) { unset($open[$day]); continue; }
                    if (isset($open[$day]) && $visits[$open[$day]]['k'] === $key && $visits[$open[$day]]['e'] === $s) {
                        $visits[$open[$day]]['e'] = $e;
                    } else {
                        $visits[] = ['d' => $day, 's' => $s, 'e' => $e, 'l' => $label, 'k' => $key];
                        $open[$day] = count($visits) - 1;
                    }
                }
            }
        }
        usort($visits, fn ($a, $b) => [$a['d'], $a['s']] <=> [$b['d'], $b['s']]);
        return ['staff' => $staff, 'visits' => array_map(fn ($v) => ['d' => $v['d'], 's' => $v['s'], 'e' => $v['e'], 'l' => $v['l']], $visits)];
    }

    // ------------------------------------------------------------------ Eşleştirme

    public static function key(string $label): string
    {
        return mb_substr(KatipImport::fold($label), 0, 300);
    }

    /** @return list<string> */
    private static function tokens(string $s): array
    {
        $t = preg_split('/[^A-Z0-9]+/', KatipImport::fold($s), -1, PREG_SPLIT_NO_EMPTY);
        // "MOSB" = Manisa Organize Sanayi Bölgesi (firma adlarında açık yazılır)
        if (in_array('MOSB', $t, true)) { $t = array_merge(array_diff($t, ['MOSB']), ['MANISA', 'BOLGESI']); }
        return array_values(array_unique(array_filter($t, fn ($w) => !in_array($w, self::STOP, true) && strlen($w) > 1)));
    }

    /** Personeli adından bulur (Türkçe harf farkına duyarsız); bulunamazsa null */
    public function findStaff(string $name): ?int
    {
        $k = KatipImport::fold($name);
        if ($k === '') { return null; }
        foreach ($this->em->getConnection()->fetchAllAssociative("SELECT STAFF_ID, FULL_NAME FROM sht_staff WHERE COMPANY_ID = ? AND RECORD_FL > 0", [$this->companyId]) as $r) {
            if (KatipImport::fold((string) $r['FULL_NAME']) === $k) { return (int) $r['STAFF_ID']; }
        }
        return null;
    }

    /**
     * Çizelgedeki her yazılış için öneri. Dönüş: yazılış anahtarı → ['label', 'status', 'customerId', 'candidates' => [['id','name','score','own']]]
     * status: ALIAS (daha önce eşleştirilmiş) | AUTO (tek ve tam eşleşme) | CHOOSE (seçilmeli) | IGNORE (ziyaret değil olarak kayıtlı)
     * @param list<array{d: int, s: int, e: int, l: string}> $visits
     */
    public function suggest(int $staffId, array $visits): array
    {
        $conn = $this->em->getConnection();
        $alias = [];
        foreach ($conn->fetchAllAssociative("SELECT LABEL_KEY, CUSTOMER_ID FROM sht_weekly_alias WHERE COMPANY_ID = ? AND STAFF_ID = ? AND RECORD_FL > 0",
                                           [$this->companyId, $staffId]) as $a) {
            $alias[$a['LABEL_KEY']] = $a['CUSTOMER_ID'] === null ? 0 : (int) $a['CUSTOMER_ID'];
        }
        $names = [];
        foreach ($conn->fetchAllAssociative("SELECT c.CUSTOMER_ID, c.CUSTOMER_NAME, c.ADDRESS, c.CITY, MAX(CASE WHEN a.STAFF_ID = ? THEN 1 ELSE 0 END) own
                  FROM sht_customer c LEFT JOIN sht_assignment a ON a.CUSTOMER_ID = c.CUSTOMER_ID AND a.END_FILE_ID IS NULL AND a.RECORD_FL > 0
                 WHERE c.COMPANY_ID = ? AND c.RECORD_FL > 0 GROUP BY c.CUSTOMER_ID, c.CUSTOMER_NAME, c.ADDRESS, c.CITY", [$staffId, $this->companyId]) as $c) {
            $names[(int) $c['CUSTOMER_ID']] = ['name' => (string) $c['CUSTOMER_NAME'], 'own' => (int) $c['own'] === 1,
                                               'addr' => trim(mb_substr((string) $c['ADDRESS'], 0, 70) . ' ' . (string) $c['CITY']),
                                               'nameTok' => self::tokens((string) $c['CUSTOMER_NAME']),
                                               'addrTok' => self::tokens((string) $c['ADDRESS'] . ' ' . (string) $c['CITY'])];
        }

        $out = [];
        foreach ($visits as $v) {
            $key = self::key($v['l']);
            if (isset($out[$key])) { $out[$key]['count']++; continue; }
            $row = ['label' => $v['l'], 'key' => $key, 'count' => 1, 'status' => 'CHOOSE', 'customerId' => null, 'candidates' => []];
            if (isset($alias[$key])) {
                if ($alias[$key] === 0) { $row['status'] = 'IGNORE'; }
                elseif (isset($names[$alias[$key]])) { $row['status'] = 'ALIAS'; $row['customerId'] = $alias[$key]; }
            }
            if ($row['status'] === 'CHOOSE') {
                $lt = self::tokens($v['l']);
                $scored = [];
                foreach ($names as $id => $n) {
                    if ($lt === []) { break; }
                    $inName = count(array_intersect($lt, $n['nameTok']));
                    $inAddr = count(array_intersect($lt, $n['addrTok']));
                    $cover = ($inName + 0.5 * min($inAddr, count($lt) - $inName)) / count($lt);
                    if ($inName === 0) { continue; }
                    $extra = count($n['nameTok']) - $inName;   // etiketin açıklamadığı sözcük sayısı (az = daha iyi)
                    $scored[] = ['id' => $id, 'name' => $n['name'], 'score' => round($cover - 0.01 * $extra + ($n['own'] ? 0.05 : 0), 3), 'cover' => $cover, 'own' => $n['own'], 'addr' => $n['addr']];
                }
                usort($scored, fn ($a, $b) => $b['score'] <=> $a['score']);
                $row['candidates'] = array_map(fn ($c) => ['id' => $c['id'], 'name' => $c['name'], 'addr' => $c['addr'], 'score' => $c['score'], 'own' => $c['own']], array_slice($scored, 0, 8));
                $best = $scored[0] ?? null;
                $second = $scored[1] ?? null;
                if ($best !== null && $best['cover'] >= 0.99 && ($second === null || $second['score'] < $best['score'] - 0.05)) {
                    $row['status'] = 'AUTO';
                    $row['customerId'] = $best['id'];
                }
            }
            $out[$key] = $row;
        }
        return array_values($out);
    }

    // ------------------------------------------------------------------ Kaydet + görev üret

    /**
     * @param list<array{d: int, s: int, e: int, l: string, c: int}> $visits  c: firma (0 = ziyaret değil, alınmaz)
     * @return array{programId: int, visits: int, from: string, to: string, removed: int, inserted: int, skipped: int}
     */
    public function apply(int $staffId, \DateTimeImmutable $validFrom, string $fileName, array $visits, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $conn = $this->em->getConnection();
        $userId = (int) ($_SESSION['USER_ID'] ?? 0) ?: null;
        if ($conn->fetchOne("SELECT COUNT(*) FROM sht_staff WHERE STAFF_ID = ? AND COMPANY_ID = ? AND RECORD_FL > 0", [$staffId, $this->companyId]) < 1) {
            throw new \RuntimeException('ERR_STAFF');
        }
        // Firma ve alan doğrulama
        $valid = array_map('intval', $conn->fetchFirstColumn("SELECT CUSTOMER_ID FROM sht_customer WHERE COMPANY_ID = ? AND RECORD_FL > 0", [$this->companyId]));
        $valid = array_flip($valid);
        $slots = [];
        $alias = [];
        foreach ($visits as $v) {
            $key = self::key((string) $v['l']);
            $c = (int) ($v['c'] ?? 0);
            if ($c > 0 && !isset($valid[$c])) { throw new \RuntimeException('ERR_CUSTOMER'); }
            $alias[$key] = $c;
            if ($c === 0) { continue; }
            $d = (int) $v['d']; $s = (int) $v['s']; $e = (int) $v['e'];
            if ($d < 1 || $d > 7 || $s < 0 || $e > 1440 || $e <= $s) { throw new \RuntimeException('ERR_SLOT'); }
            $slots[] = ['d' => $d, 's' => $s, 'e' => $e, 'c' => $c, 'l' => mb_substr((string) $v['l'], 0, 120)];
        }
        if ($slots === []) { throw new \RuntimeException('ERR_EMPTY'); }

        $conn->beginTransaction();
        try {
            // Yeni çizelgeden sonraki (aynı ya da ileri tarihli) eski çizelgeler geçersiz
            $conn->executeStatement("UPDATE sht_weekly_program SET RECORD_FL = 0, D_AT = SYSDATETIME(), D_BY = ?
                                      WHERE COMPANY_ID = ? AND STAFF_ID = ? AND RECORD_FL > 0 AND VALID_FROM >= ?",
                                    [$userId, $this->companyId, $staffId, $validFrom->format('Y-m-d')]);
            $conn->executeStatement("INSERT INTO sht_weekly_program (COMPANY_ID, STAFF_ID, VALID_FROM, FILE_NAME, VISIT_COUNT, SLOTS, C_BY)
                                      VALUES (?, ?, ?, ?, ?, ?, ?)",
                                    [$this->companyId, $staffId, $validFrom->format('Y-m-d'), mb_substr($fileName, 0, 200), count($slots),
                                     json_encode($slots, JSON_UNESCAPED_UNICODE), $userId]);
            $programId = (int) $conn->lastInsertId();

            foreach ($alias as $key => $c) {
                $conn->executeStatement("DELETE FROM sht_weekly_alias WHERE COMPANY_ID = ? AND STAFF_ID = ? AND LABEL_KEY = ?", [$this->companyId, $staffId, $key]);
                $conn->executeStatement("INSERT INTO sht_weekly_alias (COMPANY_ID, STAFF_ID, LABEL_KEY, CUSTOMER_ID, C_BY) VALUES (?, ?, ?, ?, ?)",
                                        [$this->companyId, $staffId, $key, $c > 0 ? $c : null, $userId]);
            }

            $from = max($validFrom, $today);
            $to = $this->horizon($from);
            $res = $this->generate($staffId, $from, $to, true);
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }
        $this->notifyChanged($staffId, $from, $to);
        return ['programId' => $programId, 'visits' => count($slots)] + $res;
    }

    /** Görevlerin üretileceği son gün: bu ayın sonu ya da planlardan yayınlanmış en son gün (hangisi ileriyse) */
    public function horizon(\DateTimeImmutable $from): \DateTimeImmutable
    {
        $end = $from->modify('last day of this month');
        $pub = $this->em->getConnection()->fetchOne("SELECT MAX(v.VISIT_DATE) FROM sht_task t JOIN sht_plan_visit v ON v.VISIT_ID = t.PLAN_VISIT_ID
                                                     WHERE t.COMPANY_ID = ?", [$this->companyId]);
        if ($pub) {
            $p = new \DateTimeImmutable((string) $pub);
            if ($p > $end) { $end = $p; }
        }
        return $end;
    }

    /** Personelin çizelgesi olan günlerin görevlerini yeniden üretir. @return array{from: string, to: string, removed: int, inserted: int, skipped: int} */
    public function generate(int $staffId, \DateTimeImmutable $from, \DateTimeImmutable $to, bool $replace): array
    {
        $conn = $this->em->getConnection();
        $f = $from->format('Y-m-d');
        $t = $to->format('Y-m-d');
        $userId = (int) ($_SESSION['USER_ID'] ?? 0) ?: null;
        $removed = 0;

        $st = $conn->fetchAssociative("SELECT s.ROLE, p.PERSONEL_ID FROM sht_staff s
                                         LEFT JOIN sht_personel p ON p.PERSONEL_ID = s.PERSONEL_ID AND p.RECORD_FL > 0 AND p.ACTIVE_FL = 'Y'
                                        WHERE s.STAFF_ID = ? AND s.COMPANY_ID = ?", [$staffId, $this->companyId]);
        if ($st === false) { throw new \RuntimeException('ERR_STAFF'); }
        $personelId = $st['PERSONEL_ID'] === null ? null : (int) $st['PERSONEL_ID'];
        $title = $st['ROLE'] === 'HEKIM' ? 'İşyeri hekimi ziyareti' : 'İSG uzmanı ziyareti';

        $progs = [];   // geçerlilik başlangıcına göre artan
        foreach ($conn->fetchAllAssociative("SELECT PROGRAM_ID, VALID_FROM, SLOTS FROM sht_weekly_program
                                              WHERE COMPANY_ID = ? AND STAFF_ID = ? AND RECORD_FL > 0 ORDER BY VALID_FROM", [$this->companyId, $staffId]) as $p) {
            $progs[] = ['id' => (int) $p['PROGRAM_ID'], 'from' => substr((string) $p['VALID_FROM'], 0, 10), 'slots' => json_decode((string) $p['SLOTS'], true) ?: []];
        }
        if ($progs === []) { return ['from' => $f, 'to' => $t, 'removed' => 0, 'inserted' => 0, 'skipped' => 0]; }

        $own = "(x.PROGRAM_ID IN (SELECT PROGRAM_ID FROM sht_weekly_program WHERE STAFF_ID = :s)
                 OR x.PLAN_VISIT_ID IN (SELECT VISIT_ID FROM sht_plan_visit WHERE STAFF_ID = :s))";
        if ($replace) {
            $old = "SELECT x.TASK_ID FROM sht_task x WHERE x.COMPANY_ID = :c AND $own AND x.STATUS IN ('NEW', 'ASSIGNED') AND x.ON_THE_WAY_AT IS NULL
                       AND CAST(x.PLANNED_AT AS DATE) BETWEEN :f AND :t
                       AND NOT EXISTS (SELECT 1 FROM sht_change_request r WHERE r.TASK_ID = x.TASK_ID)";
            $p = ['c' => $this->companyId, 's' => $staffId, 'f' => $f, 't' => $t];
            $conn->executeStatement("DELETE FROM sht_task_log WHERE TASK_ID IN ($old)", $p);
            $removed = $conn->executeStatement("DELETE FROM sht_task WHERE TASK_ID IN ($old)", $p);
        }

        $set = PlanSettings::load($this->em, $this->companyId);
        $holidays = [];
        foreach (PlanSettings::dateList((string) ($set['HOLIDAYS'] ?? '')) ?? [] as $d) { $holidays[$d->format('Y-m-d')] = true; }

        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $inserted = 0;
        $skipped = 0;
        for ($day = $from; $day <= $to; $day = $day->modify('+1 day')) {
            $k = $day->format('Y-m-d');
            if (isset($holidays[$k])) { continue; }
            $active = null;
            foreach ($progs as $p) { if ($p['from'] <= $k) { $active = $p; } }
            if ($active === null) { continue; }
            $dow = (int) $day->format('N');
            foreach ($active['slots'] as $s) {
                if ((int) $s['d'] !== $dow) { continue; }
                // Aynı gün aynı firmaya bu personelin kalan görevi varsa yenisi yazılmaz: aynı başlangıç saatinde olan ya da
                // başka kaynaktan (eski plan / elle) gelen. Aynı çizelgenin aynı firma için başka saatteki ziyareti engellenmez.
                $exists = (int) $conn->fetchOne("SELECT COUNT(*) FROM sht_task x WHERE x.COMPANY_ID = :c AND x.CUSTOMER_ID = :cu AND x.STATUS <> 'CANCELLED'
                                                   AND CAST(x.PLANNED_AT AS DATE) = :d AND ($own" . ($personelId !== null ? " OR x.PERSONEL_ID = :p" : '') . ")
                                                   AND (x.PLANNED_AT = DATEADD(minute, CAST(:sm AS INT), CAST(:d2 AS DATETIME2)) OR ISNULL(x.PROGRAM_ID, 0) <> :pid)",
                    ['c' => $this->companyId, 'cu' => (int) $s['c'], 'd' => $k, 'd2' => $k, 's' => $staffId, 'sm' => (int) $s['s'], 'pid' => $active['id']]
                    + ($personelId !== null ? ['p' => $personelId] : []));
                if ($exists > 0) { $skipped++; continue; }
                $mins = (int) $s['e'] - (int) $s['s'];
                $conn->executeStatement("INSERT INTO sht_task (TITLE, DESCRIPTION, PLANNED_AT, PLANNED_END_AT, STATUS, ASSIGNED_AT, COMPANY_ID, CUSTOMER_ID,
                                                              PERSONEL_ID, C_BY, PROGRAM_ID)
                                         VALUES (?, ?, DATEADD(minute, CAST(? AS INT), CAST(? AS DATETIME2)), DATEADD(minute, CAST(? AS INT), CAST(? AS DATETIME2)), ?, ?, ?, ?, ?, ?, ?)",
                    [$title, 'Haftalık çizelge · ' . $mins . ' dk', (int) $s['s'], $k, (int) $s['e'], $k,
                     $personelId === null ? 'NEW' : 'ASSIGNED', $personelId === null ? null : $now, $this->companyId, (int) $s['c'], $personelId, $userId, $active['id']]);
                $inserted++;
            }
        }
        $conn->executeStatement("INSERT INTO sht_task_log (ACTION, STATUS_FROM, STATUS_TO, SOURCE, EVENT_AT, NOTE, COMPANY_ID, TASK_ID, PERSONEL_TO_ID, C_BY)
                                 SELECT 'CREATED', NULL, t.STATUS, 'PLAN', ?, N'Haftalık çalışma çizelgesinden', t.COMPANY_ID, t.TASK_ID, t.PERSONEL_ID, ?
                                   FROM sht_task t WHERE t.COMPANY_ID = ? AND t.PROGRAM_ID IN (SELECT PROGRAM_ID FROM sht_weekly_program WHERE STAFF_ID = ?)
                                    AND CAST(t.PLANNED_AT AS DATE) BETWEEN ? AND ? AND NOT EXISTS (SELECT 1 FROM sht_task_log l WHERE l.TASK_ID = t.TASK_ID)",
            [$now, $userId, $this->companyId, $staffId, $f, $t]);
        return ['from' => $f, 'to' => $t, 'removed' => $removed, 'inserted' => $inserted, 'skipped' => $skipped];
    }

    /** Yayın (PlanPublisher) bu aralıkta çizelgesi olan personeli buradan üretir. @return list<int> işlenen STAFF_ID'ler */
    public function generateForPublish(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $ids = array_map('intval', $this->em->getConnection()->fetchFirstColumn(
            "SELECT DISTINCT STAFF_ID FROM sht_weekly_program WHERE COMPANY_ID = ? AND RECORD_FL > 0 AND VALID_FROM <= ?",
            [$this->companyId, $to->format('Y-m-d')]));
        foreach ($ids as $sid) { $this->generate($sid, $from, $to, true); }
        return $ids;
    }

    /** Personele "programınız güncellendi" bildirimi */
    private function notifyChanged(int $staffId, \DateTimeImmutable $from, \DateTimeImmutable $to): void
    {
        $push = PushService::fromConfig($this->em);
        if ($push === null) { return; }
        $pid = $this->em->getConnection()->fetchOne("SELECT PERSONEL_ID FROM sht_staff WHERE STAFF_ID = ?", [$staffId]);
        $p = $pid ? $this->em->find(Personel::class, (int) $pid) : null;
        if ($p === null) { return; }
        $n = (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM sht_task WHERE COMPANY_ID = ? AND PERSONEL_ID = ? AND PROGRAM_ID IS NOT NULL
                                                          AND STATUS = 'ASSIGNED' AND CAST(PLANNED_AT AS DATE) BETWEEN ? AND ?",
            [$this->companyId, (int) $pid, $from->format('Y-m-d'), $to->format('Y-m-d')]);
        $push->notifyPersonel($p, 'Programınız güncellendi', $from->format('d.m.Y') . ' sonrası için ' . $n . ' ziyaret planlandı.',
                              ['type' => 'program'], 'program-update');
    }
}
