<?php
// Run from the CLI in a disposable, upgraded OpenXE checkout with the demo database
// openxe_test_f06607. Example: php tests/Integration/PaymentMethod/AutoPaidLiability.php
// The fixture writes documents, assigns real document numbers and runs the normal release code.
if (PHP_SAPI !== 'cli') {
    exit(2);
}
chdir(__DIR__ . '/../../../www');
$_SERVER['SCRIPT_FILENAME'] = getcwd() . '/index.php';
$_SERVER['HTTP_HOST'] = 'localhost';
$_GET = ['module' => 'api', 'action' => 'test'];
require '../xentral_autoloader.php';
require 'eproosystem.php';
require_once '../conf/main.conf.php';
require_once 'pages/verbindlichkeit.php';

$config = new Config();
if ($config->WFdbname !== 'openxe_test_f06607') {
    throw new RuntimeException('Configure the disposable database openxe_test_f06607 first');
}
$app = new erpooSystem($config);
$db = new PDO(
    sprintf('mysql:host=%s;port=%d;dbname=%s', $config->WFdbhost, $config->WFdbport, $config->WFdbname),
    $config->WFdbuser,
    $config->WFdbpass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$method = 'test' . bin2hex(random_bytes(5));
$fixture = $db->prepare('INSERT INTO zahlungsweisen
    (type,bezeichnung,freitext,modul,einstellungen_json,aktiv,projekt,automatischbezahlt,automatischbezahltverbindlichkeit)
    VALUES (?,?,?,?,?,1,0,?,?)');
$fixture->execute([$method, $method, '', '', '{}', 1, 0]);
$methodId = (int)$db->lastInsertId();
$flags = $db->prepare('UPDATE zahlungsweisen SET automatischbezahltverbindlichkeit=? WHERE id=?');

// The final edit() call renders the page. Only the release action is relevant here.
class PaymentFlagLiabilityController extends Verbindlichkeit {
    public function verbindlichkeit_edit($intern = false) {}
}

$module = new PaymentFlagLiabilityController($app, true);
$prepare = $db->prepare('UPDATE verbindlichkeit SET projekt=1, zahlungsweise=?, betrag=100 WHERE id=?');
$read = $db->prepare('SELECT status,belegnr,bezahlt,freigabe,rechnungsfreigabe FROM verbindlichkeit WHERE id=?');
foreach ([0, 1] as $enabled) {
    $flags->execute([$enabled, $methodId]);
    $id = (int)$module->createLiability(1, date('Y-m-d'));
    $prepare->execute([$method, $id]);
    $app->Secure->GET['id'] = $id;
    $module->verbindlichkeit_freigabe();
    $read->execute([$id]);
    $row = $read->fetch(PDO::FETCH_ASSOC);
    if ($row['belegnr'] === '') {
        throw new RuntimeException('Liability release did not assign a document number');
    }
    $observed['release'][$enabled] = $row;
    if (!$enabled) {
        $existing = $id;
    }
}
$read->execute([$existing]);
$observed['existing_after_configuration_change'] = $read->fetch(PDO::FETCH_ASSOC);
if ($module->verbindlichkeit_freigabebezahlt($existing) !== true) {
    throw new RuntimeException('Manual payment control failed');
}
$read->execute([$existing]);
$observed['manual_payment'] = $read->fetch(PDO::FETCH_ASSOC);
if ((int)$observed['manual_payment']['bezahlt'] !== 1) {
    throw new RuntimeException('Manual payment control did not set bezahlt');
}
$module->verbindlichkeit_abschliessen($existing);
$read->execute([$existing]);
$observed['closing_without_approvals_or_attachment'] = $read->fetch(PDO::FETCH_ASSOC);
echo json_encode($observed, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
