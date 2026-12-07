<?php
// Run from the CLI in a disposable, upgraded OpenXE checkout with the demo database
// openxe_test_f06606. Example: php tests/Integration/PaymentMethod/AutoPaidInvoice.php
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
require_once 'pages/rechnung.php';

$config = new Config();
if ($config->WFdbname !== 'openxe_test_f06606') {
    throw new RuntimeException('Configure the disposable database openxe_test_f06606 first');
}
$app = new erpooSystem($config);
$db = new PDO(
    sprintf('mysql:host=%s;port=%d;dbname=%s', $config->WFdbhost, $config->WFdbport, $config->WFdbname),
    $config->WFdbuser,
    $config->WFdbpass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
// Match the OpenXE mysqli connection for legacy demo fixtures with mandatory TEXT columns.
$db->exec("SET SESSION sql_mode = ''");
$method = 'test' . bin2hex(random_bytes(5));
$fixture = $db->prepare('INSERT INTO zahlungsweisen
    (type,bezeichnung,aktiv,projekt,automatischbezahlt,automatischbezahltverbindlichkeit)
    VALUES (?,?,1,0,?,?)');
$fixture->execute([$method, $method, 0, 1]);
$methodId = (int)$db->lastInsertId();
$flags = $db->prepare('UPDATE zahlungsweisen SET automatischbezahlt=? WHERE id=?');

$invoice = new Rechnung($app, true);
$draft = $db->prepare("INSERT INTO rechnung
    (projekt,adresse,status,belegnr,zahlungsweise,zahlungsstatus,soll,waehrung,datum,angelegtam)
    VALUES (1,1,'angelegt','',?,'offen',100,'EUR',CURRENT_DATE,NOW())");
$read = $db->prepare('SELECT status,belegnr,zahlungsstatus,bezahlt_am,mahnwesenfestsetzen
    FROM rechnung WHERE id=?');
foreach ([0, 1] as $enabled) {
    $flags->execute([$enabled, $methodId]);
    $draft->execute([$method]);
    $id = (int)$db->lastInsertId();
    $invoice->RechnungFreigabe($id);
    $read->execute([$id]);
    $row = $read->fetch(PDO::FETCH_ASSOC);
    if ($row['status'] !== 'freigegeben' || $row['belegnr'] === '') {
        throw new RuntimeException('Invoice release failed');
    }
    $expected = $enabled ? 'bezahlt' : 'offen';
    if ($row['zahlungsstatus'] !== $expected) {
        throw new RuntimeException("Released invoice: expected $expected, found " . $row['zahlungsstatus']);
    }
    if ($enabled && ($row['bezahlt_am'] === null || (int)$row['mahnwesenfestsetzen'] !== 1)) {
        throw new RuntimeException('Missing payment date or dunning status set by manual marking');
    }
    if (!$enabled) {
        $existing = $id;
    }
}
$notes = $db->prepare("SELECT COUNT(*) FROM rechnung_protokoll
    WHERE rechnung=? AND grund='Automatisch als bezahlt markiert (Zahlungsweise)'");
$app->erp->BelegFreigabe('rechnung', $id);
$notes->execute([$id]);
if ((int)$notes->fetchColumn() !== 1) {
    throw new RuntimeException('Automatic payment was logged more or less than once');
}
$app->erp->BelegFreigabe('rechnung', $existing);
$invoice->rechnung_zahlstatus_berechnen($existing);
$read->execute([$existing]);
if ($read->fetch(PDO::FETCH_ASSOC)['zahlungsstatus'] !== 'offen') {
    throw new RuntimeException('Existing invoice was changed after the flag was enabled');
}
$payments = $db->prepare('SELECT COUNT(*) FROM fibu_buchungen
    WHERE (von_typ=\'rechnung\' AND von_id=?) OR (nach_typ=\'rechnung\' AND nach_id=?)');
$payments->execute([$id, $id]);
if ((int)$payments->fetchColumn() !== 0) {
    throw new RuntimeException('A financial posting was created');
}
foreach (['bezahlt', 'abgebucht'] as $preservedStatus) {
    $draft->execute([$method]);
    $preservedId = (int)$db->lastInsertId();
    $db->prepare('UPDATE rechnung SET zahlungsstatus=?, bezahlt_am=? WHERE id=?')
        ->execute([$preservedStatus, '2020-01-02', $preservedId]);
    $app->erp->BelegFreigabe('rechnung', $preservedId);
    $read->execute([$preservedId]);
    $row = $read->fetch(PDO::FETCH_ASSOC);
    if ($row['zahlungsstatus'] !== $preservedStatus || $row['bezahlt_am'] !== '2020-01-02') {
        throw new RuntimeException('Existing payment state was overwritten');
    }
}
echo "Invoice release, repeated release, financial postings and existing-invoice control passed\n";

// The same type can have different settings for the company and a specific project.
require_once 'pages/api.php';
$api = new Api($app, true);
$projectMethod = 'scope' . bin2hex(random_bytes(5));
$setMethod = $db->prepare('INSERT INTO zahlungsweisen
    (type,bezeichnung,aktiv,projekt,automatischbezahlt) VALUES (?,?,1,?,?)');
$setMethod->execute([$projectMethod, $projectMethod, 0, 0]);
$setMethod->execute([$projectMethod, $projectMethod, 1, 1]);
$db->exec("DELETE FROM firmendaten_werte WHERE name='schnellanlegen_ohnefreigabe'");
$db->exec("INSERT INTO firmendaten_werte (name,typ,wert) VALUES ('schnellanlegen_ohnefreigabe','int','1')");
if ((int)$app->erp->Firmendaten('schnellanlegen_ohnefreigabe', '', true) !== 1) {
    throw new RuntimeException('Quick release was not enabled');
}

foreach ([0 => 'offen', 1 => 'bezahlt'] as $project => $expected) {
    foreach (['BelegFreigabe', 'SchnellFreigabe', 'ApiRechnungFreigabe'] as $action) {
        $draft->execute([$projectMethod]);
        $id = (int)$db->lastInsertId();
        $db->prepare('UPDATE rechnung SET projekt=? WHERE id=?')->execute([$project, $id]);
        if ($action === 'SchnellFreigabe') {
            $db->prepare('UPDATE rechnung SET belegnr=? WHERE id=?')->execute(['RESERVED' . $id, $id]);
        }
        if ($action === 'ApiRechnungFreigabe') {
            $api->ApiRechnungFreigabe(true, $id);
        } else {
            $app->erp->$action('rechnung', $id);
        }
        $read->execute([$id]);
        $row = $read->fetch(PDO::FETCH_ASSOC);
        if ($row['status'] !== 'freigegeben' || $row['zahlungsstatus'] !== $expected
            || ($action === 'SchnellFreigabe' && $row['belegnr'] !== 'RESERVED' . $id)) {
            throw new RuntimeException("$action did not use project $project for the payment method");
        }
    }
}

$order = $db->prepare("INSERT INTO auftrag (projekt,adresse,status,belegnr,zahlungsweise,waehrung,datum)
    VALUES (1,1,'angelegt','',?,'EUR',CURRENT_DATE)");
$order->execute([$projectMethod]);
$orderId = (int)$db->lastInsertId();
$article = $db->query('SELECT MIN(id) FROM artikel WHERE geloescht=0')->fetchColumn();
$db->prepare("INSERT INTO auftrag_position (auftrag,artikel,menge,preis,waehrung,umsatzsteuer,bezeichnung)
    VALUES (?,?,1,100,'EUR','normal','Test')")->execute([$orderId,$article]);
$positionId = (int)$db->lastInsertId();
$fromOrder = $app->erp->WeiterfuehrenAuftragZuRechnung($orderId);
foreach (['freigegeben', 'versendet'] as $preservedStatus) {
    $db->prepare('UPDATE rechnung SET status=? WHERE id=?')->execute([$preservedStatus, $existing]);
    $app->erp->WeiterfuehrenAuftragZuRechnung($orderId, null, null, $existing);
    $read->execute([$existing]);
    $row = $read->fetch(PDO::FETCH_ASSOC);
    if ($row['zahlungsstatus'] !== 'offen' || $row['status'] !== $preservedStatus) {
        throw new RuntimeException('Forwarding into an existing invoice changed its document or payment status');
    }
}
$db->prepare("INSERT INTO lieferschein (projekt,adresse,status,belegnr,auftragid,datum)
    VALUES (1,1,'freigegeben','TEST',?,CURRENT_DATE)")->execute([$orderId]);
$delivery = (int)$db->lastInsertId();
$db->prepare("INSERT INTO lieferschein_position (lieferschein,auftrag_position_id,artikel,menge,bezeichnung)
    VALUES (?,?,?,1,'Test')")->execute([$delivery,$positionId,$article]);
$fromDelivery = $app->erp->WeiterfuehrenLieferscheinZuRechnung($delivery);
foreach ([$fromOrder, $fromDelivery] as $documentId) {
    $read->execute([$documentId]);
    $row = $read->fetch(PDO::FETCH_ASSOC);
    if ($row['status'] !== 'freigegeben' || $row['zahlungsstatus'] !== 'bezahlt') {
        throw new RuntimeException('Forwarded invoice did not use the payment method from the order');
    }
}
echo "Quick release, API, project settings and document forwarding passed\n";
