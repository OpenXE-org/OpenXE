<?php

declare(strict_types=1);

require_once __DIR__ . '/../../classes/Modules/Verbindlichkeit/Service/IncomingEInvoiceImportService.php';

use Xentral\Modules\Verbindlichkeit\Service\IncomingEInvoiceImportService;

/** Minimal in-memory DB double; no OpenXE bootstrap or database is required. */
class IncomingEInvoiceImportMockDB
{
    public $addresses = [];
    public $orders = [];
    public $liabilities = [];
    public $fileVersions = [];
    public $docscan = [];
    public $updates = [];
    public $queries = [];
    public $sha256ColumnExists = true;
    public $liabilityColumns = [
        'steuersatz_normal' => true,
        'steuersatz_ermaessigt' => true,
        'ust_befreit' => true,
    ];
    private $lastInsertId = 0;

    public function real_escape_string($value)
    {
        return addslashes((string)$value);
    }

    public function SelectArr($sql)
    {
        $this->queries[] = $sql;
        if (stripos($sql, 'SHOW COLUMNS FROM `datei_version`') !== false) {
            return $this->sha256ColumnExists ? [['Field' => 'sha256']] : [];
        }
        if (stripos($sql, 'SHOW COLUMNS FROM `verbindlichkeit`') !== false) {
            if (preg_match("/LIKE '([^']+)'/i", $sql, $matches) !== 1) {
                return [];
            }
            $column = $matches[1];
            return !empty($this->liabilityColumns[$column]) ? [['Field' => $column]] : [];
        }
        if (stripos($sql, 'FROM `adresse`') !== false) {
            return array_values(array_filter($this->addresses, static function (array $address): bool {
                return (int)($address['geloescht'] ?? 0) === 0;
            }));
        }
        if (stripos($sql, 'FROM `bestellung`') !== false) {
            $number = $this->extractQuotedComparison($sql, 'belegnr');
            return array_values(array_filter($this->orders, static function (array $order) use ($number): bool {
                return (string)$order['belegnr'] === $number;
            }));
        }

        return [];
    }

    public function SelectRow($sql)
    {
        $this->queries[] = $sql;
        if (stripos($sql, 'FROM `datei_version`') !== false) {
            $sha256 = $this->extractQuotedComparison($sql, 'sha256');
            foreach (array_reverse($this->fileVersions, true) as $fileId => $versions) {
                foreach (array_reverse($versions) as $version) {
                    if (($version['sha256'] ?? '') === $sha256 && $sha256 !== '') {
                        return ['file_id' => $fileId];
                    }
                }
            }
            return null;
        }
        if (stripos($sql, 'FROM `verbindlichkeit`') !== false) {
            $adresseId = 0;
            if (preg_match('/`adresse`\s*=\s*(\d+)/', $sql, $matches) === 1) {
                $adresseId = (int)$matches[1];
            }
            $invoiceNumber = $this->extractQuotedComparison($sql, 'rechnung');
            $issueDate = $this->extractQuotedComparison($sql, 'rechnungsdatum');
            $amountTarget = null;
            if (preg_match('/ABS\(`betrag`\s*-\s*([0-9.]+)\)/i', $sql, $amountMatch) === 1) {
                $amountTarget = (float)$amountMatch[1];
            }
            foreach (array_reverse($this->liabilities, true) as $liability) {
                if ((int)($liability['adresse'] ?? 0) !== $adresseId
                    || (string)($liability['rechnung'] ?? '') !== $invoiceNumber
                    || (string)($liability['status'] ?? '') === 'storniert') {
                    continue;
                }
                if ($issueDate !== '' && (string)($liability['rechnungsdatum'] ?? '') !== $issueDate) {
                    continue;
                }
                if ($amountTarget !== null && abs((float)($liability['betrag'] ?? 0.0) - $amountTarget) >= 0.01) {
                    continue;
                }
                return $liability;
            }
        }

        return null;
    }

    public function Select($sql)
    {
        $this->queries[] = $sql;
        return null;
    }

    public function Update($sql)
    {
        $this->updates[] = $sql;
        if (stripos($sql, 'UPDATE `verbindlichkeit`') === 0) {
            if (preg_match('/WHERE `id` = (\d+)/i', $sql, $matches) !== 1) {
                return;
            }
            $id = (int)$matches[1];
            if (!isset($this->liabilities[$id])) {
                $this->liabilities[$id] = ['id' => $id, 'status' => 'angelegt'];
            }
            foreach ($this->extractAssignments($sql) as $column => $value) {
                $this->liabilities[$id][$column] = $value;
            }
            return;
        }
        if (stripos($sql, 'UPDATE `datei_version`') === 0) {
            $sha256 = $this->extractQuotedComparison($sql, 'sha256');
            if (preg_match('/WHERE `datei` = (\d+)/i', $sql, $matches) !== 1) {
                return;
            }
            $fileId = (int)$matches[1];
            if (!empty($this->fileVersions[$fileId])) {
                $lastVersion = count($this->fileVersions[$fileId]) - 1;
                $this->fileVersions[$fileId][$lastVersion]['sha256'] = $sha256;
            }
        }
    }

    public function Insert($sql)
    {
        $this->queries[] = $sql;
        if (stripos($sql, 'INSERT INTO `docscan`') !== false) {
            $this->lastInsertId = count($this->docscan) + 1;
            $fileId = 0;
            if (preg_match('/VALUES\s*\(NULL,\s*(\d+)/i', $sql, $matches) === 1) {
                $fileId = (int)$matches[1];
            }
            $this->docscan[] = ['id' => $this->lastInsertId, 'datei' => $fileId];
        }
    }

    public function GetInsertID()
    {
        return $this->lastInsertId;
    }

    private function extractQuotedComparison(string $sql, string $column): string
    {
        $pattern = '/`' . preg_quote($column, '/') . "`\\s*=\\s*'((?:\\\\.|[^'\\\\])*)'/";
        if (preg_match($pattern, $sql, $matches) !== 1) {
            return '';
        }

        return stripcslashes($matches[1]);
    }

    private function extractAssignments(string $sql): array
    {
        $result = [];
        $stringPattern = '/`([^`]+)`\\s*=\\s*\'((?:\\\\.|[^\'\\\\])*)\'/';
        if (preg_match_all($stringPattern, $sql, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $result[$match[1]] = stripcslashes($match[2]);
            }
        }
        $numberPattern = '/`([^`]+)`\\s*=\\s*(-?\\d+(?:\\.\\d+)?)(?=,|\\s)/';
        if (preg_match_all($numberPattern, $sql, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $result[$match[1]] = strpos($match[2], '.') !== false
                    ? (float)$match[2]
                    : (int)$match[2];
            }
        }

        return $result;
    }
}

class IncomingEInvoiceImportMockERP
{
    public $db;
    public $createdLiabilities = [];
    public $files = [];
    public $keywords = [];
    public $failNextFileCreate = false;
    private $nextLiabilityId = 1;
    private $nextFileId = 100;

    public function __construct($db)
    {
        $this->db = $db;
    }

    public function CreateVerbindlichkeit($adresse = '', $datum = null)
    {
        $id = $this->nextLiabilityId++;
        $this->createdLiabilities[] = ['id' => $id, 'adresse' => $adresse, 'datum' => $datum];
        $this->db->liabilities[$id] = [
            'id' => $id,
            'status' => 'angelegt',
            'adresse' => (int)$adresse,
            'rechnung' => '',
            'rechnungsdatum' => $datum,
            'eingangsdatum' => $datum,
        ];

        return $id;
    }

    public function CreateDateiWithStichwort(
        $name,
        $titel,
        $beschreibung,
        $nummer,
        $datei,
        $ersteller,
        $subjekt,
        $objekt,
        $parameter,
        $path = '',
        $without_log = false,
        $geschuetzt = null,
        int $sort = -1
    ) {
        $fileId = $this->createFileRecord(
            $name,
            $titel,
            $beschreibung,
            $datei,
            $ersteller,
            $geschuetzt,
            'CreateDateiWithStichwort'
        );
        $this->AddDateiStichwort($fileId, $subjekt, $objekt, $parameter);

        return $fileId;
    }

    public function CreateDatei(
        $name,
        $titel,
        $beschreibung,
        $nummer,
        $datei,
        $ersteller,
        $without_log = false,
        $path = '',
        $geschuetzt = null
    ) {
        return $this->createFileRecord(
            $name,
            $titel,
            $beschreibung,
            $datei,
            $ersteller,
            $geschuetzt,
            'CreateDatei'
        );
    }

    public function AddDateiStichwort($id, $subjekt, $objekt, $parameter)
    {
        $this->keywords[] = [
            'file_id' => $id,
            'subjekt' => $subjekt,
            'objekt' => $objekt,
            'parameter' => $parameter,
        ];
    }

    private function createFileRecord($name, $title, $description, $content, $creator, $protected, $method): int
    {
        if (!empty($this->failNextFileCreate)) {
            $this->failNextFileCreate = false;
            throw new RuntimeException('Simulated DMS write failure');
        }
        $fileId = $this->nextFileId++;
        $this->files[$fileId] = [
            'id' => $fileId,
            'name' => $name,
            'title' => $title,
            'description' => $description,
            'content' => $content,
            'ersteller' => $creator,
            'geschuetzt' => $protected,
            'method' => $method,
        ];
        $this->db->fileVersions[$fileId] = [[
            'id' => $fileId,
            'datei' => $fileId,
            'version' => 1,
            'dateiname' => $name,
            'sha256' => '',
        ]];

        return $fileId;
    }
}

class IncomingEInvoiceImportMockParser
{
    public $results = [];
    public $calls = [];

    public function parseContent(string $content, string $filename = ''): ?array
    {
        $this->calls[] = ['content' => $content, 'filename' => $filename];

        return array_key_exists($content, $this->results) ? $this->results[$content] : null;
    }
}

class IncomingEInvoiceImportTest
{
    private $passed = 0;
    private $failed = 0;

    public function run(): void
    {
        echo "====================================================\n";
        echo "IncomingEInvoiceImportService Standalone Unit Tests\n";
        echo "====================================================\n";

        $this->testSupplierAndOrderMatching();
        $this->testTaxBuckets();
        $this->testSkonto();
        $this->testDuplicateDetection();
        $this->testProtectedArchiveAndEml();
        $this->testUnknownSupplier();
        $this->testPdfDocscanFallback();
        $this->testDmsFailureRollsBackLiabilityAndAllowsRetry();
        $this->testUnknownSupplierDuplicateDetection();

        echo "----------------------------------------------------\n";
        echo "Tests completed: {$this->passed} passed, {$this->failed} failed.\n";
        echo "====================================================\n";
        if ($this->failed > 0) {
            exit(1);
        }
    }

    private function testSupplierAndOrderMatching(): void
    {
        echo "\nTest 1: Supplier matching (VAT, IBAN, name) and BT-13 order matching\n";
        [$service, $db] = $this->createEnvironment();
        $db->addresses = [
            ['id' => 99, 'name' => 'Deleted', 'ustid' => 'DE123456789', 'iban' => '', 'email' => '', 'geloescht' => 1],
            ['id' => 11, 'name' => 'VAT Supplier', 'ustid' => 'DE 123 456 789', 'iban' => '', 'email' => '', 'geloescht' => 0],
            ['id' => 12, 'name' => 'IBAN Supplier', 'ustid' => '', 'iban' => 'DE89 3704 0044 0532 0130 00', 'email' => '', 'geloescht' => 0],
            ['id' => 13, 'name' => 'Exact Name GmbH', 'ustid' => '', 'iban' => '', 'email' => '', 'geloescht' => 0],
        ];
        $db->orders = [
            ['id' => 501, 'belegnr' => 'PO-100', 'adresse' => 77],
            ['id' => 502, 'belegnr' => 'PO-100', 'adresse' => 11],
        ];

        $vatInvoice = $this->parsedInvoice([
            'document' => ['order_reference' => 'PO-100'],
            'seller' => ['name' => 'Other Name', 'vat_id' => 'de-123.456 789'],
        ]);
        $vatResult = $service->populateLiabilityFromParsedInvoice(1, $vatInvoice);
        $this->assertSame(11, $vatResult['adresse_id'], 'Normalized USt-IdNr. has first matching priority');
        $this->assertSame(502, $vatResult['bestellung'], 'BT-13 prefers purchase order of matched supplier');

        $ibanInvoice = $this->parsedInvoice([
            'seller' => ['name' => 'Unknown', 'vat_id' => '', 'iban' => 'de89-3704-0044-0532-0130-00'],
        ]);
        $ibanResult = $service->populateLiabilityFromParsedInvoice(2, $ibanInvoice);
        $this->assertSame(12, $ibanResult['adresse_id'], 'Normalized IBAN matches supplier');

        $nameInvoice = $this->parsedInvoice([
            'seller' => ['name' => 'Exact Name GmbH', 'vat_id' => '', 'iban' => ''],
        ]);
        $nameResult = $service->populateLiabilityFromParsedInvoice(3, $nameInvoice);
        $this->assertSame(13, $nameResult['adresse_id'], 'Exact supplier name matches as fallback');
    }

    private function testTaxBuckets(): void
    {
        echo "\nTest 2: Mixed 19% / 7% tax buckets and VAT exemption\n";
        [$service, $db] = $this->createEnvironment();
        $db->addresses = [
            ['id' => 13, 'name' => 'Exact Name GmbH', 'ustid' => '', 'iban' => '', 'email' => '', 'geloescht' => 0],
        ];

        $mixed = $this->parsedInvoice([
            'tax_breakdown' => [
                ['category' => 'S', 'rate' => 19.0, 'taxable_amount' => 100.0, 'tax_amount' => 19.0, 'exemption_reason' => ''],
                ['category' => 'S', 'rate' => 7.0, 'taxable_amount' => 50.0, 'tax_amount' => 3.5, 'exemption_reason' => ''],
            ],
        ]);
        $mixedResult = $service->populateLiabilityFromParsedInvoice(10, $mixed);
        $this->assertFloatEquals(19.0, $mixedResult['steuersatz_normal'], '19% is the normal tax rate');
        $this->assertFloatEquals(100.0, $mixedResult['summenormal'], '19% taxable amount uses normal bucket');
        $this->assertFloatEquals(7.0, $mixedResult['steuersatz_ermaessigt'], '7% is the reduced tax rate');
        $this->assertFloatEquals(50.0, $mixedResult['summeermaessigt'], '7% taxable amount uses reduced bucket');
        $this->assertFloatEquals(19.0, $db->liabilities[10]['ustnormal'], 'Legacy normal-rate DB column is populated');
        $this->assertFloatEquals(7.0, $db->liabilities[10]['steuersatz_ermaessigt'], 'Explicit reduced-rate DB column is populated');
        $this->assertSame(0, $mixedResult['ust_befreit'], 'Mixed taxable invoice is not VAT exempt');

        $exempt = $this->parsedInvoice([
            'totals' => ['tax_inclusive_amount' => 200.0, 'payable_amount' => 200.0],
            'tax_breakdown' => [
                ['category' => 'E', 'rate' => 0.0, 'taxable_amount' => 200.0, 'tax_amount' => 0.0, 'exemption_reason' => 'Steuerfrei'],
            ],
        ]);
        $exemptResult = $service->populateLiabilityFromParsedInvoice(11, $exempt);
        $this->assertSame(1, $exemptResult['ust_befreit'], '0% category E marks invoice as VAT exempt');
        $this->assertSame(1, $db->liabilities[11]['ust_befreit'], 'VAT exemption is persisted');
        $this->assertFloatEquals(0.0, $exemptResult['steuersatz_normal'], 'Exempt invoice has no positive normal rate');
    }

    private function testSkonto(): void
    {
        echo "\nTest 3: Skonto percent and calculated skontobis\n";
        [$service, $db] = $this->createEnvironment();
        $db->addresses = [
            ['id' => 13, 'name' => 'Exact Name GmbH', 'ustid' => '', 'iban' => '', 'email' => '', 'geloescht' => 0],
        ];
        $parsed = $this->parsedInvoice([
            'skonto' => ['percent' => 2.5, 'days' => 10, 'due_date' => ''],
        ]);
        $result = $service->populateLiabilityFromParsedInvoice(20, $parsed);
        $this->assertFloatEquals(2.5, $result['skonto'], 'Skonto percent is imported');
        $this->assertSame('2026-11-11', $result['skontobis'], 'Skonto date is issue date plus ten days');
        $this->assertSame('2026-11-11', $db->liabilities[20]['skontobis'], 'Skonto date is persisted');
    }

    private function testDuplicateDetection(): void
    {
        echo "\nTest 4: SHA-256 and supplier + invoice-number duplicate detection\n";
        [$service, $db, $erp, $parser] = $this->createEnvironment();
        $db->addresses = [
            ['id' => 13, 'name' => 'Exact Name GmbH', 'ustid' => '', 'iban' => '', 'email' => '', 'geloescht' => 0],
        ];
        $content = '<Invoice>same-attachment</Invoice>';
        $parser->results[$content] = $this->parsedInvoice([
            'document' => ['invoice_number' => 'RE-SHA-1'],
        ]);
        $first = $service->importAttachment($content, 'same.xml');
        $second = $service->importAttachment($content, 'same.xml');
        $this->assertSame('imported', $first['status'], 'First SHA-256 attachment is imported');
        $this->assertSame('duplicate', $second['status'], 'Identical attachment is idempotent');
        $this->assertSame($first['file_id'], $second['file_id'], 'SHA-256 duplicate returns original DMS file');
        $this->assertSame(1, count($parser->calls), 'SHA-256 duplicate is detected before parsing');
        $this->assertSame(1, count($erp->createdLiabilities), 'SHA-256 duplicate creates no second liability');

        [$service2, $db2, $erp2, $parser2] = $this->createEnvironment();
        $db2->addresses = $db->addresses;
        $contentA = '<Invoice>version-a</Invoice>';
        $contentB = '<Invoice>version-b</Invoice>';
        $parser2->results[$contentA] = $this->parsedInvoice([
            'document' => ['invoice_number' => 'RE-DUP-1'],
        ]);
        $parser2->results[$contentB] = $this->parsedInvoice([
            'document' => ['invoice_number' => 'RE-DUP-1'],
        ]);
        $firstInvoice = $service2->importAttachment($contentA, 'a.xml');
        $secondInvoice = $service2->importAttachment($contentB, 'b.xml');
        $this->assertSame('duplicate', $secondInvoice['status'], 'Different file with same supplier and invoice number is duplicate');
        $this->assertSame($firstInvoice['liability_id'], $secondInvoice['liability_id'], 'Business duplicate returns existing liability');
        $this->assertSame(1, count($erp2->createdLiabilities), 'Business duplicate creates no additional liability');
    }

    private function testProtectedArchiveAndEml(): void
    {
        echo "\nTest 5: GoBD protected original file, audit note and .eml archive\n";
        [$service, $db, $erp, $parser] = $this->createEnvironment();
        $db->addresses = [
            ['id' => 13, 'name' => 'Exact Name GmbH', 'ustid' => '', 'iban' => '', 'email' => '', 'geloescht' => 0],
        ];
        $content = '<Invoice>archive-me</Invoice>';
        $eml = "From: sender@example.test\r\nMessage-ID: <mail-42@example.test>\r\n\r\nOriginal mail";
        $parser->results[$content] = $this->parsedInvoice([
            'document' => ['invoice_number' => 'RE-ARCHIVE-1'],
        ]);
        $result = $service->importAttachment($content, 'archive.xml', [
            'sender_email' => 'sender@example.test',
            'subject' => 'Invoice archive test',
            'message_id' => '<mail-42@example.test>',
            'eml_content' => $eml,
            'save_eml' => true,
        ]);

        $this->assertSame('imported', $result['status'], 'E-invoice with mail archive is imported');
        $this->assertSame(2, count($erp->files), 'Original XML and original EML are both archived');
        foreach ($erp->files as $file) {
            $this->assertSame(true, $file['geschuetzt'], 'DMS file ' . $file['name'] . ' is geschuetzt=true');
        }
        $this->assertSame($content, $erp->files[$result['file_id']]['content'], 'Original XML bytes are unchanged');
        $emlFiles = array_values(array_filter($erp->files, static function (array $file): bool {
            return substr($file['name'], -4) === '.eml';
        }));
        $this->assertSame(1, count($emlFiles), 'Exactly one .eml attachment is created');
        $this->assertSame($eml, $emlFiles[0]['content'], 'Original EML bytes are unchanged');
        $this->assertSame('Belege', $erp->keywords[0]['subjekt'], 'Original invoice uses DMS subject Belege');
        $this->assertSame('Sonstige', $erp->keywords[1]['subjekt'], 'EML uses DMS subject Sonstige');
        $this->assertSame('Verbindlichkeit', $erp->keywords[1]['objekt'], 'EML is linked to the liability');
        $this->assertSame($result['liability_id'], $erp->keywords[1]['parameter'], 'EML link contains liability ID');

        $expectedHash = hash('sha256', $content);
        $this->assertSame($expectedHash, $result['sha256'], 'Attachment hash is returned');
        $this->assertSame($expectedHash, $db->fileVersions[$result['file_id']][0]['sha256'], 'SHA-256 is stored in datei_version');
        $audit = $db->liabilities[$result['liability_id']]['internebemerkung'];
        $this->assertStringContains('Format: ubl_invoice', $audit, 'Audit note contains source format');
        $this->assertStringContains('SHA-256: ' . $expectedHash, $audit, 'Audit note contains SHA-256');
        $this->assertStringContains('Absender: sender@example.test', $audit, 'Audit note contains sender');
        $this->assertStringContains('Message-ID: <mail-42@example.test>', $audit, 'Audit note contains Message-ID');
    }

    private function testUnknownSupplier(): void
    {
        echo "\nTest 6: Unknown supplier creates klaerfall\n";
        [$service, $db, $erp, $parser] = $this->createEnvironment();
        $content = '<Invoice>unknown-supplier</Invoice>';
        $parser->results[$content] = $this->parsedInvoice([
            'seller' => [
                'name' => 'Unknown Supplier Ltd.',
                'vat_id' => 'GB999999999',
                'iban' => '',
                'email' => 'nobody@example.test',
            ],
        ]);
        $result = $service->importAttachment($content, 'unknown.xml');
        $this->assertSame('imported', $result['status'], 'Unknown supplier does not prevent invoice import');
        $this->assertSame(true, $result['klaerfall'], 'Import result flags klaerfall');
        $liability = $db->liabilities[$result['liability_id']];
        $this->assertSame(0, $liability['adresse'], 'Unknown supplier leaves address unassigned');
        $this->assertSame(1, $liability['klaerfall'], 'klaerfall=1 is persisted');
        $this->assertStringContains(
            'Lieferant konnte nicht automatisch zugeordnet werden',
            $liability['klaergrund'],
            'klaergrund explains failed supplier matching'
        );
        $this->assertStringContains('Unknown Supplier Ltd.', $liability['klaergrund'], 'klaergrund retains supplier details');
    }

    private function testPdfDocscanFallback(): void
    {
        echo "\nTest 7: Normal PDF without XML uses protected DocScan fallback\n";
        [$service, $db, $erp, $parser] = $this->createEnvironment();
        $pdf = "%PDF-1.4\nordinary invoice PDF without embedded XML\n%%EOF";
        $result = $service->importAttachment($pdf, 'ordinary.pdf');
        $this->assertSame('docscan', $result['status'], 'Unsupported PDF is routed to DocScan');
        $this->assertSame(1, count($db->docscan), 'DocScan row is created');
        $this->assertSame($result['file_id'], $db->docscan[0]['datei'], 'DocScan row references DMS file');
        $this->assertSame(true, $erp->files[$result['file_id']]['geschuetzt'], 'DocScan PDF is geschuetzt=true');
        $this->assertSame($pdf, $erp->files[$result['file_id']]['content'], 'Normal PDF bytes are unchanged');
        $this->assertSame('DocScan', $erp->keywords[0]['objekt'], 'DMS keyword links file to DocScan');
        $this->assertSame(hash('sha256', $pdf), $db->fileVersions[$result['file_id']][0]['sha256'], 'PDF hash is stored');

        $duplicate = $service->importAttachment($pdf, 'ordinary.pdf');
        $this->assertSame('duplicate', $duplicate['status'], 'Repeated normal PDF is idempotent');
        $this->assertSame(1, count($db->docscan), 'Repeated PDF does not create a second DocScan row');
    }

    private function testDmsFailureRollsBackLiabilityAndAllowsRetry(): void
    {
        echo "\nTest 8: DMS archival failure rolls back draft liability (GoBD completeness)\n";

        [$service, $db, $erp, $parser] = $this->createEnvironment();
        $db->addresses = [
            ['id' => 7, 'ustid' => 'DE999888777', 'iban' => '', 'email' => '', 'name' => 'Test AG', 'geloescht' => 0],
        ];
        $content = '<Invoice>DMS-FAIL-TEST</Invoice>';
        $parser->results[$content] = $this->parsedInvoice([
            'document' => ['invoice_number' => 'RE-FAIL-1'],
            'seller' => ['vat_id' => 'DE999888777', 'name' => 'Test AG'],
        ]);

        $erp->failNextFileCreate = true;
        $threw = false;
        try {
            $service->importAttachment($content, 'fail.xml');
        } catch (RuntimeException $e) {
            $threw = true;
        }

        $this->assertSame(true, $threw, 'DMS archival failure throws exception so mail stays UNSEEN for retry');
        $this->assertSame('storniert', $db->liabilities[1]['status'], 'Half-created liability is marked storniert on DMS failure');

        // Retry after transient DMS outage must import cleanly (not falsely return duplicate!)
        $retry = $service->importAttachment($content, 'fail.xml');
        $this->assertSame('imported', $retry['status'], 'Retry after DMS failure imports cleanly and archives GoBD original');
        $this->assertSame(true, $retry['file_id'] > 0, 'Retry archived original file in DMS');
    }

    private function testUnknownSupplierDuplicateDetection(): void
    {
        echo "\nTest 9: Duplicate detection even for unknown suppliers (adresse = 0)\n";

        [$service, $db, $erp, $parser] = $this->createEnvironment();
        $contentA = '<Invoice>UNKNOWN-SUP-V1</Invoice>';
        $contentB = '<Invoice>UNKNOWN-SUP-V2-RERENDERED</Invoice>';
        $parsed = $this->parsedInvoice([
            'document' => ['invoice_number' => 'RE-UNK-99', 'issue_date' => '2026-11-20'],
            'seller' => ['name' => 'Unbekannt GmbH', 'vat_id' => ''],
            'totals' => ['payable_amount' => 238.00, 'tax_inclusive_amount' => 238.00],
        ]);
        $parser->results[$contentA] = $parsed;
        $parser->results[$contentB] = $parsed;

        $first = $service->importAttachment($contentA, 'unk1.xml');
        $this->assertSame('imported', $first['status'], 'First unknown-supplier invoice imported as klaerfall');

        $second = $service->importAttachment($contentB, 'unk2.xml');
        $this->assertSame('duplicate', $second['status'], 'Second unknown-supplier invoice with same number/date/amount detected as duplicate');
    }

    /**
     * @return array{0: IncomingEInvoiceImportService, 1: IncomingEInvoiceImportMockDB, 2: IncomingEInvoiceImportMockERP, 3: IncomingEInvoiceImportMockParser}
     */
    private function createEnvironment(): array
    {
        $db = new IncomingEInvoiceImportMockDB();
        $erp = new IncomingEInvoiceImportMockERP($db);
        $app = new stdClass();
        $app->DB = $db;
        $app->erp = $erp;
        $parser = new IncomingEInvoiceImportMockParser();
        $service = new IncomingEInvoiceImportService($app, $parser);

        return [$service, $db, $erp, $parser];
    }

    private function parsedInvoice(array $overrides = []): array
    {
        $parsed = [
            'format' => 'ubl_invoice',
            'xml_filename' => 'invoice.xml',
            'raw_xml' => '<Invoice />',
            'sha256' => hash('sha256', '<Invoice />'),
            'xml_sha256' => hash('sha256', '<Invoice />'),
            'profile' => ['customization_id' => 'urn:cen.eu:en16931:2017', 'profile_id' => ''],
            'document' => [
                'invoice_number' => 'RE-2026-001',
                'issue_date' => '2026-11-01',
                'due_date' => '2026-11-15',
                'type_code' => '380',
                'currency' => 'EUR',
                'buyer_reference' => 'BUYER-REF-1',
                'order_reference' => '',
                'payment_terms' => '',
                'notes' => [],
            ],
            'seller' => [
                'name' => 'Exact Name GmbH',
                'street' => 'Lieferantenweg 1',
                'zip' => '12345',
                'city' => 'Musterstadt',
                'country' => 'DE',
                'vat_id' => '',
                'tax_number' => '',
                'email' => '',
                'phone' => '',
                'iban' => '',
                'bic' => '',
                'account_name' => '',
            ],
            'buyer' => [
                'name' => 'OpenXE Kunde',
                'street' => '',
                'zip' => '',
                'city' => '',
                'country' => 'DE',
                'vat_id' => '',
                'customer_number' => '',
            ],
            'totals' => [
                'line_extension_amount' => 100.0,
                'tax_exclusive_amount' => 100.0,
                'tax_total_amount' => 19.0,
                'tax_inclusive_amount' => 119.0,
                'prepaid_amount' => 0.0,
                'payable_amount' => 119.0,
            ],
            'tax_breakdown' => [
                ['category' => 'S', 'rate' => 19.0, 'taxable_amount' => 100.0, 'tax_amount' => 19.0, 'exemption_reason' => ''],
            ],
            'skonto' => ['percent' => 0.0, 'days' => 0, 'due_date' => ''],
            'lines' => [],
        ];

        foreach (['profile', 'document', 'seller', 'buyer', 'totals', 'skonto'] as $section) {
            if (isset($overrides[$section])) {
                $parsed[$section] = array_replace($parsed[$section], $overrides[$section]);
                unset($overrides[$section]);
            }
        }
        foreach ($overrides as $key => $value) {
            $parsed[$key] = $value;
        }

        return $parsed;
    }

    private function assertSame($expected, $actual, string $message): void
    {
        if ($expected === $actual) {
            $this->pass($message);
            return;
        }
        $this->fail($message, $expected, $actual);
    }

    private function assertFloatEquals(float $expected, $actual, string $message): void
    {
        if (is_numeric($actual) && abs($expected - (float)$actual) < 0.00001) {
            $this->pass($message);
            return;
        }
        $this->fail($message, $expected, $actual);
    }

    private function assertStringContains(string $needle, string $haystack, string $message): void
    {
        if (strpos($haystack, $needle) !== false) {
            $this->pass($message);
            return;
        }
        $this->fail($message, $needle, $haystack);
    }

    private function pass(string $message): void
    {
        $this->passed++;
        echo "  [PASS] {$message}\n";
    }

    private function fail(string $message, $expected, $actual): void
    {
        $this->failed++;
        echo "  [FAIL] {$message}\n";
        echo '         Expected: ' . var_export($expected, true) . "\n";
        echo '         Actual:   ' . var_export($actual, true) . "\n";
    }
}

$test = new IncomingEInvoiceImportTest();
$test->run();
