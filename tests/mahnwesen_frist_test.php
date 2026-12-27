<?php

require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/www/pages/mahnwesen.php';

// Legacy page code reads these unset locals; leave its unrelated behavior intact.
set_error_handler(static function ($severity, $message) {
    if ($severity === E_WARNING && preg_match('/^Undefined variable \$(sprache|_datum|projekt|cc|msg)$/', $message)) {
        return true;
    }
    return false;
});

$passed = 0;
$failed = 0;
function assertSame($expected, $actual, string $label): void
{
    global $passed, $failed;
    if ($expected !== $actual) {
        $failed++;
        fwrite(STDERR, 'FAIL '.$label.': expected '.var_export($expected, true).', got '.var_export($actual, true).PHP_EOL);
        return;
    }
    $passed++;
}

class FristTpl
{
    public array $values = [];
    public function Set($key, $value) { $this->values[$key] = $value; }
    public function Parse(...$args) {}
}

class FristDb
{
    public array $updates = [];
    public array $invoice = [];
    public array $stages = [['tage' => '35'], ['tage' => '7'], ['tage' => '21']];
    public function SelectArr($sql) {
        if (strpos($sql, 'SELECT tage FROM mahnwesen') !== false) { return $this->stages; }
        return strpos($sql, 'r.*') !== false ? [$this->invoice] : [];
    }
    public function Select($sql) { return ''; }
    public function Update($sql) { $this->updates[] = $sql; }
}

class FristErp
{
    public array $config = [];
    public array $mailResults = [];
    public array $protocol = [];
    public function GetKonfiguration($key) { return $this->config[$key] ?? ''; }
    public function SetKonfigurationValue($key, $value) { $this->config[$key] = $value; }
    public function RechteVorhanden(...$args) { return true; }
    public function FormatDate($value) { return $value; }
    public function GetGeschaeftsBriefBetreff(...$args) { return '{MAHNDATUM}|{FRIST}'; }
    public function GetGeschaeftsBriefText(...$args) { return '{MAHNDATUM}|{FRIST}'; }
    public function GetSaldoDokument(...$args) { return ['betrag' => '-100.00', 'waehrung' => 'EUR']; }
    public function EUR($value) { return number_format((float)$value, 2, ',', '.'); }
    public function ParseVars($mapping, $text) {
        foreach ($mapping as $key => $value) { $text = str_replace('{'.strtoupper($key).'}', $value, $text); }
        return $text;
    }
    public function ParseUserVars($type, $id, $text) { return $text; }
    public function MailSend(...$args) { return array_shift($this->mailResults); }
    public function RechnungProtokoll($id, $text) { $this->protocol[] = [$id, $text]; }
    public function __call($method, $args) { return ''; }
}

class FristPage extends Mahnwesen
{
    public $app;
}

class FristSendPage extends FristPage
{
    public array $crm = [];
    public function MahnwesenMessage($id) {
        return ['mail' => true, 'druck' => false, 'betreff' => 'Mahnung', 'body' => 'Text',
            'rechnung' => ['belegnr' => (string)$id, 'email' => 'test@example.org', 'projekt' => 1]];
    }
    public function MahnungCRM(string $typ, array $rechnung, $betreff, $text, $fileid, $filename) {
        $this->crm[] = $rechnung['belegnr'];
    }
}

class RechnungPDF
{
    public string $filename = 'mahnung.pdf';
    public static array $files = [];
    public function __construct(...$args) {}
    public function GetRechnung(...$args) {}
    public function displayTMP() {
        $path = tempnam(sys_get_temp_dir(), 'frist_');
        self::$files[] = $path;
        return $path;
    }
}

function makeApp(array $post = []): object
{
    $session = new Xentral\Components\Http\Session\Session([]);
    return (object)[
        'DB' => new FristDb(), 'erp' => new FristErp(), 'Tpl' => new FristTpl(),
        'Container' => new class($session) {
            public function __construct(public $session) {}
            public function get($key) { return $this->session; }
        },
        'Secure' => new class($post) {
            public function __construct(public array $post) {}
            public function GetPOST($key) { return $this->post[$key] ?? ''; }
            public function GetGET($key) { return ''; }
        },
        'User' => new class {
            public function GetName() { return 'Test'; }
            public function GetParameter($key) { return ''; }
            public function SetParameter(...$args) {}
        },
        'YUI' => new class { public function TableSearch(...$args) {} },
    ];
}

assertSame(true, method_exists(Mahnwesen::class, 'BerechneFristTage'), 'Frist method exists');
if (method_exists(Mahnwesen::class, 'BerechneFristTage')) {
    foreach ([
        [[7,21,35], 21, 14, 14], [[7,21,35], 7, 14, 14],
        [[7,21,35], 35, 10, 10], [[35,7,21], 7, 14, 14], [[0,5], 0, 14, 5],
        [[], 35, 0, 1], [[7,7,21], 7, 14, 14], [[7], 7, -5, 1],
        [['7','21','35'], 21, 14, 14],
    ] as [$stages, $current, $fallback, $expected]) {
        assertSame($expected, Mahnwesen::BerechneFristTage($stages, $current, $fallback), 'Frist '.json_encode([$stages, $current, $fallback]));
    }
}

$app = makeApp();
$app->DB->invoice = array_fill_keys(['adresse','sprache','kundennummer','projekt','auftrag','buchhaltung',
    'lieferschein','datum_de','datum','belegnr','doppel','freitext','ustid','soll','ist','land','mahnwesen_datum',
    'mahnwesen_datum_de','zahlungsweise','zahlungsstatus','zahlungszieltage','zahlungszieltageskonto',
    'zahlungszielskonto','waehrung','mahn_name','mahn_tage','mahn_gebuehr','heute','mahn_mail','mahn_druck','email'], '');
$app->DB->invoice['mahn_tage'] = '21';
$app->DB->invoice['mahnwesen_datum'] = '2000-01-01';
$app->DB->invoice['mahnwesen_datum_de'] = '01.01.2000';
$page = new FristPage($app, true);
$expected = date('d.m.Y').'|'.date('d.m.Y', strtotime('+14 days'));
assertSame($expected, $page->MahnwesenMessage(1)['body'], 'Message uses creation date and next stage');
$app->DB->invoice['mahn_tage'] = '35';
$app->erp->config['mahnwesen_frist_letzte_stufe'] = '10';
assertSame(date('d.m.Y').'|'.date('d.m.Y', strtotime('+10 days')), $page->MahnwesenMessage(1)['betreff'], 'Last stage uses configured fallback');

$app = makeApp();
$page = new FristPage($app, true);
$page->mahnwesen_einstellungen();
assertSame(14, $app->Tpl->values['FRIST_LETZTE_STUFE'] ?? null, 'Settings default');
$token = $app->Tpl->values['CSRF_TOKEN'] ?? '';
$app->Secure->post = ['submit' => 'Speichern', 'frist_letzte_stufe' => '10', 'csrf_token' => $token];
$page->mahnwesen_einstellungen();
assertSame(10, $app->erp->config['mahnwesen_frist_letzte_stufe'] ?? null, 'Settings saved');
$app->Secure->post = [];
$page->mahnwesen_einstellungen();
assertSame(10, $app->Tpl->values['FRIST_LETZTE_STUFE'] ?? null, 'Saved setting reloaded');
$token = $app->Tpl->values['CSRF_TOKEN'] ?? '';
$app->Secure->post = ['submit' => 'Speichern', 'frist_letzte_stufe' => '0', 'csrf_token' => $token];
$page->mahnwesen_einstellungen();
assertSame(10, $app->erp->config['mahnwesen_frist_letzte_stufe'] ?? null, 'Invalid interval rejected');
$app->Secure->post = ['submit' => 'Speichern', 'frist_letzte_stufe' => '20', 'csrf_token' => 'invalid'];
$page->mahnwesen_einstellungen();
assertSame(10, $app->erp->config['mahnwesen_frist_letzte_stufe'] ?? null, 'Invalid CSRF rejected');

$app = makeApp(['sel_aktion' => 'mahnen', 'auswahl' => [101, 102]]);
$app->erp->mailResults = [0, 1];
$page = new FristSendPage($app, true);
try {
    $page->mahnwesen_list();
    assertSame(['102'], $page->crm, 'Failed mail creates no CRM success');
    assertSame([[102, 'Mahnung versendet']], $app->erp->protocol, 'Only successful mail logged');
    assertSame(['UPDATE rechnung set mahnwesen_datum = CURRENT_DATE, versendet_mahnwesen = 1 WHERE id = 102'], $app->DB->updates, 'Only successful invoice updated');
    assertSame(true, strpos($app->Tpl->values['MESSAGE'] ?? '', 'Fehler beim E-Mail-Versand bei Rechnung 101') !== false, 'Mail error displayed');
} finally {
    foreach (RechnungPDF::$files as $path) { if (is_file($path)) { unlink($path); } }
}

restore_error_handler();
echo "$passed passed, $failed failed".PHP_EOL;
exit($failed > 0 ? 1 : 0);
