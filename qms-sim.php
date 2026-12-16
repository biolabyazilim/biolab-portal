<?php
// GEÇİCİ TANI BETİĞİ: QMS panel isteğini komut satırında taklit eder (web'de gizli kalan hata ekrana düşer). Kullanımdan sonra silin.
//   php -d display_errors=1 qms-sim.php [ekran/php/dosya@istek] [kullanıcı kimliği, varsayılan 1]
$root = __DIR__;
chdir($root . '/public/lib/php/proxy');
require $root . '/vendor/autoload.php';
use Biolab\Core\Http\Session;
Session::start(Session::QMS_NAME);
$uid = (int) ($argv[2] ?? 1);
parse_str($argv[3] ?? '', $_POST);   // üçüncü parametre: POST alanları (örn. NC_ID=3&MONTH=2026-12)
$_SESSION = ['USER_ID' => $uid, 'USERNAME' => 'x', 'FULL_NAME' => 'x', 'COMPANY_ID' => 1, 'COMPANY_CODE' => 'BIOLAB', 'COMPANY_NAME' => 'x', 'lang' => 'tr', 'langCultureInfo' => 'tr',
    'LOGIN_START_TIME' => time(), 'SESSION_CODE' => 'ABC', 'LAST_ACTIVITY' => time(), 'USER_ID_PARENT' => 1, 'PERSON_NAME' => 'x', 'PERSON_SURNAME' => '', 'IS_OWNER' => false];
$sid = session_id();
session_write_close();
$_COOKIE[Session::QMS_NAME] = $sid;
$_SERVER['REQUEST_METHOD'] = 'POST';
// Varsayılan: Kullanıcılar ekranı seçenekleri. Başka istek: php qms-sim.php qms_dashboard/php/qmsDashboard-1.0.0@getMine
$_GET['app'] = '../../../apps/biolab-qms/' . ($argv[1] ?? 'qms_user/php/qmsUser-1.0.0@getOptions');
$_REQUEST = $_GET;
require $root . '/lib/php/proxy/jsonp.php';
