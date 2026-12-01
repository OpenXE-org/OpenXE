<?php

declare(strict_types=1);

/**
 * Standalone unit tests for MailClient MIME decoding, IMAP BODY.PEEK[] / RFC 822 .eml assembly,
 * and DMS CreateDatei / AddDateiVersion write & SHA-256 verification.
 *
 * Run with: php tests/Unit/MailClientEInvoiceTest.php
 */

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../www/lib/class.erpapi.php';

use Laminas\Mail\Protocol\Imap as LaminasImapProtocol;
use Xentral\Components\EInvoice\EInvoiceParserService;
use Xentral\Components\MailClient\Client\ImapMailClient;
use Xentral\Components\MailClient\Config\ImapMailClientConfig;
use Xentral\Components\MailClient\Data\MailAttachmentData;
use Xentral\Components\MailClient\Data\MailMessageHeaderValue;
use Xentral\Components\MailClient\Data\MailMessagePartData;

final class FakeImapProtocol extends LaminasImapProtocol
{
    /** @var array<int, array<string, mixed>> */
    public array $fetchCalls = [];

    /** @var array<string, mixed> */
    public array $nextFetchResponse = [];

    public function __construct()
    {
        // Intentionally skip parent network constructor
    }

    public function logout()
    {
        return true;
    }

    public function fetch($items, $from, $to = null, $uid = false)
    {
        $this->fetchCalls[] = [
            'items' => (array)$items,
            'from' => $from,
            'to' => $to,
            'uid' => $uid,
        ];

        return $this->nextFetchResponse;
    }
}

final class FakeErpDb
{
    public int $nextFileId = 1;
    public int $nextVersionId = 100;
    public int $lastInsertId = 0;

    /** @var array<int, array<string, mixed>> */
    public array $files = [];

    /** @var array<int, array<string, mixed>> */
    public array $versions = [];

    /** @var string[] */
    public array $queries = [];

    public function real_escape_string(string $value): string
    {
        return addslashes($value);
    }

    public function SelectArr(string $sql): array
    {
        $this->queries[] = $sql;
        return [];
    }

    public function Select(string $sql)
    {
        $this->queries[] = $sql;
        if (stripos($sql, "SHOW COLUMNS FROM `datei_version` LIKE 'sha256'") !== false) {
            return 'sha256';
        }
        if (preg_match("/SELECT ifnull\(max\(version\),0\) FROM datei_version WHERE datei='(\d+)'/i", $sql, $m)) {
            $fileId = (int)$m[1];
            $max = 0;
            foreach ($this->versions as $v) {
                if ((int)$v['datei'] === $fileId && (int)$v['version'] > $max) {
                    $max = (int)$v['version'];
                }
            }
            return $max;
        }
        if (stripos($sql, 'SELECT parameter FROM datei_stichwoerter') !== false) {
            return '';
        }

        return '';
    }

    public function Insert(string $sql): int
    {
        return $this->InsertWithoutLog($sql);
    }

    public function InsertWithoutLog(string $sql): int
    {
        $this->queries[] = $sql;
        if (stripos($sql, 'INSERT INTO datei (') !== false) {
            $id = $this->nextFileId++;
            $this->files[$id] = ['id' => $id, 'geloescht' => 0];
            $this->lastInsertId = $id;
            return $id;
        }
        if (stripos($sql, 'INSERT INTO datei_version') !== false) {
            $id = $this->nextVersionId++;
            $fileId = 0;
            if (preg_match("/VALUES\s*\('','(\d+)'/i", $sql, $m)) {
                $fileId = (int)$m[1];
            }
            $this->versions[$id] = [
                'id' => $id,
                'datei' => $fileId,
                'version' => 1,
                'size' => 0,
                'sha256' => '',
            ];
            $this->lastInsertId = $id;
            return $id;
        }

        return 0;
    }

    public function GetInsertID(): int
    {
        return $this->lastInsertId;
    }

    public function Update(string $sql): void
    {
        $this->queries[] = $sql;
        if (preg_match("/UPDATE datei SET geloescht = 1 WHERE id = '(\d+)'/i", $sql, $m)) {
            $id = (int)$m[1];
            if (isset($this->files[$id])) {
                $this->files[$id]['geloescht'] = 1;
            }
            return;
        }
        if (preg_match("/UPDATE datei_version SET `size` = '(\d+)' WHERE id = '(\d+)'/i", $sql, $m)) {
            $vid = (int)$m[2];
            if (isset($this->versions[$vid])) {
                $this->versions[$vid]['size'] = (int)$m[1];
            }
            return;
        }
        if (preg_match("/UPDATE datei_version SET `sha256` = '([a-f0-9]{64})' WHERE id = '(\d+)'/i", $sql, $m)) {
            $vid = (int)$m[2];
            if (isset($this->versions[$vid])) {
                $this->versions[$vid]['sha256'] = $m[1];
            }
        }
    }

    public function Delete(string $sql): void
    {
        $this->queries[] = $sql;
        if (preg_match("/DELETE FROM datei_version WHERE id = '(\d+)'/i", $sql, $m)) {
            unset($this->versions[(int)$m[1]]);
        }
    }
}

final class FakeErpUser
{
    public function GetFirma(): int
    {
        return 1;
    }
}

final class FakeErpApp
{
    public FakeErpDb $DB;
    public FakeErpUser $User;
    public stdClass $Conf;
    public erpAPI $erp;

    public function __construct(string $userdataDir)
    {
        $this->DB = new FakeErpDb();
        $this->User = new FakeErpUser();
        $this->Conf = new stdClass();
        $this->Conf->WFuserdata = $userdataDir;
        $this->Conf->WFdbname = 'testdb';
        $erpRef = new ReflectionClass(erpAPI::class);
        $this->erp = $erpRef->newInstanceWithoutConstructor();
        $this->erp->app = $this;
    }
}

final class MailClientEInvoiceTest
{
    private int $passed = 0;
    private int $failed = 0;

    private function assertTrue(bool $cond, string $label): void
    {
        if ($cond) {
            echo "  [PASS] {$label}\n";
            $this->passed++;
        } else {
            echo "  [FAIL] {$label}\n";
            $this->failed++;
        }
    }

    private function assertEquals($expected, $actual, string $label): void
    {
        if ($expected === $actual) {
            echo "  [PASS] {$label}\n";
            $this->passed++;
        } else {
            echo "  [FAIL] {$label}\n";
            echo '         Expected: ' . var_export($expected, true) . "\n";
            echo '         Actual:   ' . var_export($actual, true) . "\n";
            $this->failed++;
        }
    }

    private function sampleUblXml(string $invoiceNumber = 'RE-MIME-2026-01'): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<ubl:Invoice xmlns:ubl="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"'
            . ' xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2"'
            . ' xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2">'
            . '<cbc:ID>' . $invoiceNumber . '</cbc:ID>'
            . '<cbc:IssueDate>2026-11-15</cbc:IssueDate>'
            . '<cbc:InvoiceTypeCode>380</cbc:InvoiceTypeCode>'
            . '<cbc:DocumentCurrencyCode>EUR</cbc:DocumentCurrencyCode>'
            . '<cac:AccountingSupplierParty><cac:Party>'
            . '<cac:PartyLegalEntity><cbc:RegistrationName>Bäcker Müller GmbH</cbc:RegistrationName></cac:PartyLegalEntity>'
            . '</cac:Party></cac:AccountingSupplierParty>'
            . '<cac:LegalMonetaryTotal><cbc:TaxInclusiveAmount currencyID="EUR">119.00</cbc:TaxInclusiveAmount>'
            . '<cbc:PayableAmount currencyID="EUR">119.00</cbc:PayableAmount></cac:LegalMonetaryTotal>'
            . '</ubl:Invoice>';
    }

    private function buildMultipartRfc822(string $xmlPayload, string $encodingHeader, string $encodedBody, string $filename = 'xrechnung.xml', ?string $disposition = 'Attachment; filename="xrechnung.xml"'): string
    {
        $boundary = '----=_Part_OpenXE_2026';
        $headers = "Return-Path: <billing@lieferant.example>\r\n"
            . "From: Lieferant GmbH <billing@lieferant.example>\r\n"
            . "To: Rechnungen <rechnungen@kunde.example>\r\n"
            . "Date: Sun, 15 Nov 2026 10:15:00 +0100\r\n"
            . "Message-ID: <inv-2026-01@lieferant.example>\r\n"
            . "Subject: Ihre E-Rechnung RE-MIME-2026-01\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: multipart/mixed; boundary=\"{$boundary}\"\r\n\r\n";

        $textPart = "--{$boundary}\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n"
            . "Anbei erhalten Sie unsere XRechnung.\r\n";

        $xmlPart = "--{$boundary}\r\n"
            . "Content-Type: application/xml; name=\"{$filename}\"\r\n"
            . "Content-Transfer-Encoding: {$encodingHeader}\r\n";
        if ($disposition !== null) {
            $xmlPart .= "Content-Disposition: {$disposition}\r\n";
        }
        $xmlPart .= "\r\n{$encodedBody}\r\n--{$boundary}--\r\n";

        return $headers . $textPart . $xmlPart;
    }

    public function testMimeAttachmentDecodingAndTypeDetection(): void
    {
        echo "\nTest 1: MailAttachmentData case-insensitive BASE64, quoted-printable & XML MIME detection (Issue #9)\n";
        $xml = $this->sampleUblXml();
        $b64 = chunk_split(base64_encode($xml));

        $attUpper = new MailAttachmentData('xrechnung.xml', $b64, 'application/xml', 'BASE64');
        $this->assertEquals($xml, $attUpper->getContent(), 'Uppercase BASE64 decodes to exact XML');

        $attMixed = new MailAttachmentData('xrechnung.xml', $b64, 'application/xml', ' Base64 ');
        $this->assertEquals($xml, $attMixed->getContent(), 'Whitespace-padded Base64 decodes to exact XML');

        $qpEncoded = quoted_printable_encode($xml);
        $attQp = new MailAttachmentData('xrechnung.xml', $qpEncoded, 'application/xml', 'Quoted-Printable');
        $this->assertEquals($xml, $attQp->getContent(), 'Quoted-Printable decodes to exact XML');

        // Without Content-Disposition, application/xml and text/xml must be detected as attachments
        $partAppXml = new MailMessagePartData(
            [
                'content-type' => new MailMessageHeaderValue('Content-Type', 'application/xml; name="invoice.xml"', 'ASCII'),
                'content-transfer-encoding' => new MailMessageHeaderValue('Content-Transfer-Encoding', 'BASE64', 'ASCII'),
            ],
            $b64,
            []
        );
        $this->assertEquals('application/xml', MailAttachmentData::getAttachmentPartType($partAppXml), 'application/xml detected without Content-Disposition');

        $partTextXml = new MailMessagePartData(
            [
                'content-type' => new MailMessageHeaderValue('Content-Type', 'text/xml; name="invoice.xml"', 'ASCII'),
            ],
            $xml,
            []
        );
        $this->assertEquals('text/xml', MailAttachmentData::getAttachmentPartType($partTextXml), 'text/xml detected without Content-Disposition');

        $partUpperDisp = new MailMessagePartData(
            [
                'content-disposition' => new MailMessageHeaderValue('Content-Disposition', 'ATTACHMENT; filename="xrechnung.xml"', 'ASCII'),
                'content-type' => new MailMessageHeaderValue('Content-Type', 'application/xml', 'ASCII'),
            ],
            $xml,
            []
        );
        $this->assertEquals('attachment', MailAttachmentData::getAttachmentPartType($partUpperDisp), 'Uppercase ATTACHMENT Content-Disposition detected');
    }

    public function testFullRfc822EmlAndMultipartXmlParsing(): void
    {
        echo "\nTest 2: ImapMailClient preserves full RFC 822 .eml with headers & decodes BASE64/QP XML (Issues #4 & #9)\n";
        $xml = $this->sampleUblXml('RE-QP-2026-99');
        $rawEmlQp = $this->buildMultipartRfc822($xml, 'quoted-printable', quoted_printable_encode($xml), 're-qp.xml', null);

        $config = new ImapMailClientConfig('imap.example.com', 993, 'user', 'pass', ImapMailClientConfig::AUTH_BASIC, true);
        $client = new ImapMailClient($config);
        $message = $client->parseRawRfc822($rawEmlQp, []);

        $rawOut = (string)$message->getRawContent();
        $this->assertEquals($rawEmlQp, $rawOut, 'getRawContent() returns exact full RFC 822 .eml');
        $this->assertTrue(strpos($rawOut, 'From: Lieferant GmbH <billing@lieferant.example>') !== false, 'RFC 822 .eml contains From header');
        $this->assertTrue(strpos($rawOut, 'Message-ID: <inv-2026-01@lieferant.example>') !== false, 'RFC 822 .eml contains Message-ID header');
        $this->assertTrue(strpos($rawOut, 'MIME-Version: 1.0') !== false, 'RFC 822 .eml contains MIME-Version header');

        $attachments = $message->getAttachments();
        $this->assertEquals(1, count($attachments), 'Multipart message extracts 1 XML attachment without Content-Disposition');
        $parser = new EInvoiceParserService();
        $parsed = $parser->parseContent($attachments[0]->getContent(), $attachments[0]->getFileName());
        $this->assertTrue($parsed !== null, 'Decoded quoted-printable XML parses as valid EN 16931 invoice');
        $this->assertEquals('RE-QP-2026-99', $parsed['document']['invoice_number'] ?? '', 'Parsed invoice number matches');
    }

    public function testFetchMessagePeekUsesBodyPeekWithoutSettingSeen(): void
    {
        echo "\nTest 3: ImapMailClient::fetchMessagePeek() uses BODY.PEEK[] and keeps mail UNSEEN (Issues #3 & #4)\n";
        $xml = $this->sampleUblXml('RE-PEEK-2026-07');
        $rawEml = $this->buildMultipartRfc822($xml, 'BASE64', chunk_split(base64_encode($xml)));

        $config = new ImapMailClientConfig('imap.example.com', 993, 'user', 'pass', ImapMailClientConfig::AUTH_BASIC, true);
        $client = new ImapMailClient($config);
        $fakeProtocol = new FakeImapProtocol();
        $fakeProtocol->nextFetchResponse = [
            'FLAGS' => ['\\Flagged'],
            'BODY[]' => $rawEml,
        ];

        $ref = new ReflectionClass($client);
        $prop = $ref->getProperty('protocol');
        $prop->setAccessible(true);
        $prop->setValue($client, $fakeProtocol);
        $imapProp = $ref->getProperty('imap');
        $imapProp->setAccessible(true);
        $imapStubRef = new ReflectionClass(\Laminas\Mail\Storage\Imap::class);
        $imapStub = $imapStubRef->newInstanceWithoutConstructor();
        $imapProtoProp = $imapStubRef->getProperty('protocol');
        $imapProtoProp->setAccessible(true);
        $imapProtoProp->setValue($imapStub, $fakeProtocol);
        $imapProp->setValue($client, $imapStub);

        $message = $client->fetchMessagePeek(42);
        $this->assertEquals(1, count($fakeProtocol->fetchCalls), 'Exactly one IMAP FETCH call executed');
        $this->assertEquals(['FLAGS', 'BODY.PEEK[]'], $fakeProtocol->fetchCalls[0]['items'], 'FETCH requests FLAGS and BODY.PEEK[] (never RFC822.TEXT)');
        $this->assertEquals(42, $fakeProtocol->fetchCalls[0]['from'], 'FETCH targets sequence number 42');
        $this->assertEquals(['\\Flagged' => '\\Flagged'], $message->getFlags(), 'Existing flags preserved without adding \\Seen');
        $this->assertEquals($rawEml, $message->getRawContent(), 'fetchMessagePeek returns complete RFC 822 .eml with headers');
        $this->assertEquals(1, count($message->getAttachments()), 'Attachment extracted from BODY.PEEK[] message');
        $this->assertEquals($xml, $message->getAttachments()[0]->getContent(), 'BASE64 attachment decoded cleanly from BODY.PEEK[] message');
    }

    public function testCreateDateiAndAddDateiVersionVerification(): void
    {
        echo "\nTest 4: erpAPI::CreateDatei & AddDateiVersion write/hash verification and failure cleanup (Issue #1)\n";
        $tmpBase = sys_get_temp_dir() . '/openxe_dms_test_' . bin2hex(random_bytes(4));
        mkdir($tmpBase, 0777, true);

        try {
            $app = new FakeErpApp($tmpBase);
            $payload = $this->sampleUblXml('RE-DMS-2026-01');
            $fileId = $app->erp->CreateDatei('re.xml', 'Rechnung', 'Test', '', $payload, 'TestUser', true, '', 1);
            $this->assertTrue($fileId > 0, 'CreateDatei returns positive file ID on valid write');
            $this->assertEquals(0, $app->DB->files[$fileId]['geloescht'], 'File row remains active on valid write');

            $version = reset($app->DB->versions);
            $this->assertEquals(strlen($payload), $version['size'], 'datei_version.size matches exact payload length');
            $this->assertEquals(hash('sha256', $payload), $version['sha256'], 'datei_version.sha256 matches read-back file hash');

            // Simulate unwritable target path (target is an existing regular file, not a directory)
            $blockingFile = $tmpBase . '/not_a_dir';
            file_put_contents($blockingFile, 'block');
            $failedFileId = $app->erp->CreateDatei('broken.xml', 'Broken', 'Test', '', $payload, 'TestUser', true, $blockingFile, 1);
            $this->assertEquals(0, $failedFileId, 'CreateDatei returns 0 when AddDateiVersion cannot write to disk');
            $this->assertEquals(1, $app->DB->files[2]['geloescht'], 'Broken datei row is marked geloescht = 1 on write failure');
            $this->assertEquals(1, count($app->DB->versions), 'Orphan datei_version row is removed on write failure');

            // Security regression (P0 #1): raw content equal to an existing readable server file path must NOT read that file
            $secretFile = $tmpBase . '/secret_passwd_probe.txt';
            file_put_contents($secretFile, "SECRET-SERVER-FILE-CONTENT-DO-NOT-LEAK\n" . str_repeat('X', 200));
            $rawPathFileId = $app->erp->CreateDatei('evil.xml', 'RawPathTest', 'Test', '', $secretFile, 'TestUser', true, '', 1, true);
            $this->assertTrue($rawPathFileId > 0, 'CreateDatei with isRawContent=true stores literal path string');
            $rawVersion = end($app->DB->versions);
            $this->assertEquals(strlen($secretFile), $rawVersion['size'], 'Stored size equals literal path string length, NOT target file size');
            $this->assertEquals(hash('sha256', $secretFile), $rawVersion['sha256'], 'Stored SHA-256 matches literal path string, NOT server file contents');

            // P2 #5 regression: CreateDateiWithStichwort returns 0 and skips AddDateiStichwort on write failure
            $failedStichwortFileId = $app->erp->CreateDateiWithStichwort(
                'broken.xml',
                'Broken',
                'Test',
                '',
                $payload,
                'TestUser',
                'Sonstige',
                'Verbindlichkeit',
                1,
                $blockingFile,
                true,
                1,
                -1,
                true
            );
            $this->assertEquals(0, $failedStichwortFileId, 'CreateDateiWithStichwort returns 0 when CreateDatei fails');
            $stichwortQueries = array_filter($app->DB->queries, static function (string $q): bool {
                return stripos($q, 'INSERT INTO datei_stichwoerter') !== false;
            });
            $this->assertEquals(0, count($stichwortQueries), 'No orphan datei_stichwoerter row inserted on failure');
        } finally {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($tmpBase, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($iterator as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($tmpBase);
        }
    }

    public function run(): int
    {
        echo "====================================================\n";
        echo "Running MailClient, IMAP Peek & DMS Integrity Tests\n";
        echo "====================================================\n";

        $this->testMimeAttachmentDecodingAndTypeDetection();
        $this->testFullRfc822EmlAndMultipartXmlParsing();
        $this->testFetchMessagePeekUsesBodyPeekWithoutSettingSeen();
        $this->testCreateDateiAndAddDateiVersionVerification();

        echo "\n====================================================\n";
        echo "Results: {$this->passed} passed, {$this->failed} failed\n";
        echo "====================================================\n";

        return $this->failed === 0 ? 0 : 1;
    }
}

exit((new MailClientEInvoiceTest())->run());
