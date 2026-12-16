<?php
// GEÇİCİ TANI BETİĞİ (kullanımdan sonra silin): web ile aynı bağlantı ve sorgularla departman/pozisyon sayılarını gösterir
require __DIR__ . '/vendor/autoload.php';
$em = require __DIR__ . '/bootstrap-qms.php';
$c = $em->getConnection();
$p = $c->getParams();
echo 'config: host=', $p['host'] ?? '?', ' db=', $p['dbname'] ?? '?', ' user=', $p['user'] ?? '?', PHP_EOL;
echo 'sunucu: ', $c->fetchOne('SELECT @@SERVERNAME'), ' | db: ', $c->fetchOne('SELECT DB_NAME()'), PHP_EOL;
echo 'SQL departman: ', $c->fetchOne('SELECT COUNT(*) FROM qms_department'), ' | pozisyon: ', $c->fetchOne('SELECT COUNT(*) FROM qms_position'), ' | lokasyon: ', $c->fetchOne('SELECT COUNT(*) FROM qms_location'), PHP_EOL;
$dql = $em->createQuery("SELECT d.departmentId, d.departmentName, d.activeFl FROM QMS\\ORG\\Department d WHERE IDENTITY(d.company) = :C AND d.recordFl > 0")->setParameter('C', 1);
echo 'DQL departman (şirket 1): ', count($dql->getArrayResult()), PHP_EOL;
echo 'DQL SQL: ', $dql->getSQL(), PHP_EOL;
