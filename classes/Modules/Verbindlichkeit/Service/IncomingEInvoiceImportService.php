<?php

declare(strict_types=1);

namespace Xentral\Modules\Verbindlichkeit\Service;

use RuntimeException;
use Throwable;
use Xentral\Components\EInvoice\EInvoiceParserService;

/**
 * Imports incoming EN-16931 invoices and archives their original attachments.
 */
class IncomingEInvoiceImportService
{
    /** @var mixed */
    private $app;

    /** @var mixed */
    private $parser;

    /** @var array<string, bool> */
    private $columnExistsCache = [];

    /**
     * @param mixed $app
     * @param mixed $parser
     */
    public function __construct($app, $parser = null)
    {
        $this->app = $app;
        $this->parser = $parser;
    }

    /**
     * @return array<string, mixed>
     */
    public function importAttachment(string $content, string $filename, array $context = []): array
    {
        $sha256 = hash('sha256', $content);
        $context['_sha256'] = $sha256;
        $context['ersteller'] = isset($context['ersteller']) && (string)$context['ersteller'] !== ''
            ? (string)$context['ersteller']
            : 'E-Rechnung-Import';

        $existingFile = $this->findActiveDuplicateBySha256($sha256);
        if ($existingFile !== null) {
            $existingFileId = (int)$existingFile['file_id'];
            $existingLiabilityId = (int)($existingFile['liability_id'] ?? 0);
            $result = [
                'status' => 'duplicate',
                'sha256' => $sha256,
                'file_id' => $existingFileId,
            ];
            if ($existingLiabilityId > 0) {
                $result['liability_id'] = $existingLiabilityId;
                $result['verbindlichkeit_id'] = $existingLiabilityId;
                if ($this->shouldArchiveEml($context)) {
                    $emlSha256 = hash('sha256', (string)$context['eml_content']);
                    $emlArchived = false;
                    if (!$this->isFileLinkedToLiabilityBySha256($emlSha256, $existingLiabilityId)) {
                        $this->archiveEml($filename, $existingLiabilityId, '', $context);
                        $emlArchived = true;
                    }
                    $result['eml_archived'] = $emlArchived;
                }
            }

            return $result;
        }

        $parsed = $this->getParser()->parseContent($content, $filename);
        if (empty($parsed) || empty($parsed['format'])) {
            $fallbackDocscan = !array_key_exists('fallback_docscan', $context)
                || (bool)$context['fallback_docscan'];
            if ($this->isXml($content, $filename)) {
                $result = [
                    'status' => 'unreadable_xml',
                    'klaerfall' => true,
                    'sha256' => $sha256,
                    'error' => 'XML-Anhang konnte nicht als gueltige E-Rechnung geparst werden',
                ];
                if ($fallbackDocscan) {
                    $fileId = $this->createDocscanFile(
                        $content,
                        $filename,
                        $context,
                        $sha256,
                        'Unlesbare XML-Datei – manuelle Pruefung erforderlich; SHA-256: ' . $sha256
                    );
                    $this->saveFileSha256($fileId, $sha256);
                    $result['file_id'] = $fileId;
                }

                return $result;
            }
            if ($this->isPdf($content, $filename) && $fallbackDocscan) {
                $fileId = $this->createDocscanFile($content, $filename, $context, $sha256);
                $this->saveFileSha256($fileId, $sha256);

                return [
                    'status' => 'docscan',
                    'file_id' => $fileId,
                    'sha256' => $sha256,
                ];
            }

            return [
                'status' => 'ignored',
                'reason' => 'unsupported_format',
                'sha256' => $sha256,
            ];
        }

        $adresseId = $this->matchSupplierId($parsed);
        $context['_matched_adresse_id'] = $adresseId;
        $invoiceNumber = $this->stringValue($parsed['document']['invoice_number'] ?? '');
        $issueDate = $this->normaliseDate($parsed['document']['issue_date'] ?? '', '0000-00-00');
        if ($adresseId > 0 && $invoiceNumber !== '') {
            $existingLiability = $this->findLiabilityBySupplierAndInvoice($adresseId, $invoiceNumber);
            if ($existingLiability !== null) {
                $context['_existing_liability_id'] = (int)$existingLiability['id'];
            }
        }

        $liabilityId = (int)$this->app->erp->CreateVerbindlichkeit($adresseId, $issueDate);
        if ($liabilityId <= 0) {
            throw new RuntimeException('Verbindlichkeit konnte nicht angelegt werden.');
        }

        try {
            $population = $this->populateLiabilityFromParsedInvoice($liabilityId, $parsed, $context);
            $fileId = $this->createLiabilityFile(
                $content,
                $filename,
                $liabilityId,
                'Belege',
                'E-Rechnung ' . $invoiceNumber,
                $this->buildFileDescription($parsed, $sha256),
                $invoiceNumber,
                $context
            );
            if ($fileId <= 0) {
                throw new RuntimeException('Original-E-Rechnung konnte nicht im DMS archiviert werden.');
            }
            $this->saveFileSha256($fileId, $sha256);
        } catch (\Throwable $e) {
            // Roll back half-created draft liability so no liability without GoBD original remains
            // and a subsequent retry will not falsely match as a business duplicate.
            $this->app->DB->Update(
                "UPDATE `verbindlichkeit` SET `status` = 'storniert', `klaerfall` = 1, `klaergrund` = 'Import abgebrochen: DMS-Archivierung fehlgeschlagen' WHERE `id` = {$liabilityId} LIMIT 1"
            );
            throw $e;
        }

        if ($this->shouldArchiveEml($context)) {
            // Deliberately outside the roll-back block above: the active liability and its
            // verified original remain available for exact-hash EML recovery on retry.
            $this->archiveEml($filename, $liabilityId, $invoiceNumber, $context);
        }

        return [
            'status' => 'imported',
            'liability_id' => $liabilityId,
            'file_id' => $fileId,
            'adresse_id' => $adresseId,
            'klaerfall' => (bool)$population['klaerfall'],
            'format' => (string)$parsed['format'],
            'sha256' => $sha256,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function populateLiabilityFromParsedInvoice(int $liabilityId, array $parsed, array $context = []): array
    {
        $adresseId = array_key_exists('_matched_adresse_id', $context)
            ? (int)$context['_matched_adresse_id']
            : $this->matchSupplierId($parsed);

        $document = isset($parsed['document']) && is_array($parsed['document']) ? $parsed['document'] : [];
        $seller = isset($parsed['seller']) && is_array($parsed['seller']) ? $parsed['seller'] : [];
        $totals = isset($parsed['totals']) && is_array($parsed['totals']) ? $parsed['totals'] : [];

        $invoiceNumber = $this->stringValue($document['invoice_number'] ?? '');
        $issueDate = $this->normaliseDate($document['issue_date'] ?? '', '0000-00-00');
        $dueDate = $this->normaliseDate($document['due_date'] ?? '', '0000-00-00');
        $currency = $this->stringValue($document['currency'] ?? '');
        $orderReference = $this->stringValue($document['order_reference'] ?? '');
        $bestellungId = $this->matchOrderId($orderReference, $adresseId);
        $taxBuckets = $this->calculateTaxBuckets(
            isset($parsed['tax_breakdown']) && is_array($parsed['tax_breakdown']) ? $parsed['tax_breakdown'] : []
        );

        $payableAmount = $this->nullableFloatValue($totals['payable_amount'] ?? null);
        $typeCode = $this->stringValue($parsed['type_code'] ?? '');
        if ($typeCode === '') {
            $typeCode = $this->stringValue($document['type_code'] ?? '');
        }
        $isCreditNote = ($parsed['format'] ?? '') === 'ubl_creditnote'
            || in_array($typeCode, ['381'], true);
        $betrag = $payableAmount ?? 0.0;
        if ($isCreditNote) {
            $betrag = $payableAmount !== null ? -abs($payableAmount) : 0.0;
            $taxBuckets['summenormal'] = -abs($taxBuckets['summenormal']);
            $taxBuckets['summeermaessigt'] = -abs($taxBuckets['summeermaessigt']);
        }

        $missingFields = [];
        if ($invoiceNumber === '') {
            $missingFields['invoice_number'] = true;
        }
        if ($issueDate === '0000-00-00') {
            $missingFields['issue_date'] = true;
        }
        if ($currency === '') {
            $missingFields['currency'] = true;
        }
        if ($payableAmount === null) {
            $missingFields['payable_amount'] = true;
        }
        if (isset($parsed['missing_fields']) && is_array($parsed['missing_fields'])) {
            foreach ($parsed['missing_fields'] as $missingField) {
                $missingField = $this->stringValue($missingField);
                if (in_array($missingField, ['invoice_number', 'issue_date', 'currency', 'payable_amount'], true)) {
                    $missingFields[$missingField] = true;
                }
            }
        }

        $skonto = $this->floatValue($parsed['skonto']['percent'] ?? 0);
        $skontoDays = max(0, (int)($parsed['skonto']['days'] ?? 0));
        $skontobis = $this->normaliseDate($parsed['skonto']['due_date'] ?? '', '0000-00-00');
        if ($skontobis === '0000-00-00' && $skonto != 0.0 && $skontoDays > 0 && $issueDate !== '0000-00-00') {
            $skontobis = (new \DateTimeImmutable($issueDate))->modify('+' . $skontoDays . ' days')->format('Y-m-d');
        }

        $klaerfall = $adresseId <= 0;
        $klaergrund = '';
        if ($adresseId <= 0) {
            $supplierDetails = array_filter([
                $this->stringValue($seller['name'] ?? ''),
                $this->stringValue($seller['vat_id'] ?? ''),
                $this->stringValue($seller['iban'] ?? ''),
                $this->stringValue($seller['email'] ?? ''),
            ], static function (string $value): bool {
                return $value !== '';
            });
            $klaergrund = 'Lieferant konnte nicht automatisch zugeordnet werden ('
                . (!empty($supplierDetails) ? implode(', ', $supplierDetails) : 'keine Lieferantendaten')
                . ').';
        }
        if (!empty($missingFields)) {
            $fieldLabels = [
                'invoice_number' => 'Rechnungsnummer',
                'issue_date' => 'Rechnungsdatum',
                'currency' => 'Waehrung',
                'payable_amount' => 'Zahlbetrag',
            ];
            $missingLabels = [];
            foreach ($fieldLabels as $field => $label) {
                if (!empty($missingFields[$field])) {
                    $missingLabels[] = $label;
                }
            }
            $klaerfall = true;
            $klaergrund = $this->appendKlaergrund(
                $klaergrund,
                'Pflichtangaben fehlen: ' . implode(', ', $missingLabels)
            );
        }
        $existingLiabilityId = (int)($context['_existing_liability_id'] ?? 0);
        if ($existingLiabilityId > 0) {
            $klaerfall = true;
            $klaergrund = $this->appendKlaergrund(
                $klaergrund,
                'Moegliche Dublette / geaenderte Rechnungsversion zu Verbindlichkeit #'
                    . $existingLiabilityId . ' (abweichender SHA-256)'
            );
        }
        if ($isCreditNote) {
            $klaerfall = true;
            $klaergrund = $this->appendKlaergrund(
                $klaergrund,
                'Eingangs-Gutschrift (CreditNote/Typ 381) – Betrag negativ verbucht, '
                    . 'bitte vor Buchung/Verrechnung pruefen'
            );
        }

        $auditNote = $this->buildAuditNote($parsed, $context);
        $paymentTerms = $this->stringValue($document['payment_terms'] ?? '');
        if ($paymentTerms !== '') {
            $auditNote .= "\nZahlungsbedingungen: " . $paymentTerms;
        }
        if (!empty($document['notes']) && is_array($document['notes'])) {
            foreach ($document['notes'] as $note) {
                $note = $this->stringValue($note);
                if ($note !== '') {
                    $auditNote .= "\nHinweis: " . $note;
                }
            }
        }

        $referenceParts = array_values(array_unique(array_filter([
            $invoiceNumber,
            $this->stringValue($document['buyer_reference'] ?? ''),
            $orderReference,
        ], static function (string $value): bool {
            return $value !== '';
        })));

        $fields = [
            'rechnung' => $invoiceNumber,
            'rechnungsdatum' => $issueDate,
            'eingangsdatum' => date('Y-m-d'),
            'zahlbarbis' => $dueDate,
            'betrag' => $betrag,
            'waehrung' => $currency,
            'ustid' => $this->stringValue($seller['vat_id'] ?? ''),
            'ustnormal' => $taxBuckets['steuersatz_normal'],
            'summenormal' => $taxBuckets['summenormal'],
            'ustermaessigt' => $taxBuckets['steuersatz_ermaessigt'],
            'summeermaessigt' => $taxBuckets['summeermaessigt'],
            'skonto' => $skonto,
            'skontobis' => $skontobis,
            'verwendungszweck' => implode(' | ', $referenceParts),
            'projekt' => (int)($context['projekt'] ?? 0),
            'bestellung' => $bestellungId,
            'adresse' => $adresseId,
            'internebemerkung' => $auditNote,
            'klaerfall' => $klaerfall ? 1 : 0,
            'klaergrund' => $klaergrund,
        ];

        // Newer schemas use these explicit names. The legacy rate columns above
        // remain populated as well, so the import works with both schema versions.
        $optionalFields = [
            'steuersatz_normal' => $taxBuckets['steuersatz_normal'],
            'steuersatz_ermaessigt' => $taxBuckets['steuersatz_ermaessigt'],
            'ust_befreit' => $taxBuckets['ust_befreit'],
        ];
        foreach ($optionalFields as $column => $value) {
            if ($this->columnExists('verbindlichkeit', $column)) {
                $fields[$column] = $value;
            }
        }

        $assignments = [];
        foreach ($fields as $column => $value) {
            if (is_int($value)) {
                $assignments[] = '`' . $column . '` = ' . $value;
            } elseif (is_float($value)) {
                $assignments[] = '`' . $column . '` = ' . $this->formatNumber($value);
            } else {
                $assignments[] = '`' . $column . '` = \''
                    . $this->app->DB->real_escape_string((string)$value) . '\'';
            }
        }
        $this->app->DB->Update(
            'UPDATE `verbindlichkeit` SET ' . implode(', ', $assignments)
            . ' WHERE `id` = ' . $liabilityId . ' LIMIT 1'
        );

        return array_merge($fields, [
            'liability_id' => $liabilityId,
            'adresse_id' => $adresseId,
            'bestellung' => $bestellungId,
            'klaerfall' => $klaerfall,
            'steuersatz_normal' => $taxBuckets['steuersatz_normal'],
            'summenormal' => $taxBuckets['summenormal'],
            'steuersatz_ermaessigt' => $taxBuckets['steuersatz_ermaessigt'],
            'summeermaessigt' => $taxBuckets['summeermaessigt'],
            'ust_befreit' => $taxBuckets['ust_befreit'],
        ]);
    }

    /**
     * @return mixed
     */
    private function getParser()
    {
        if ($this->parser !== null) {
            return $this->parser;
        }

        if (!class_exists(EInvoiceParserService::class)) {
            $parserFile = __DIR__ . '/../../../Components/EInvoice/EInvoiceParserService.php';
            if (is_file($parserFile)) {
                require_once $parserFile;
            }
        }
        $parserClass = EInvoiceParserService::class;
        $this->parser = new $parserClass();

        return $this->parser;
    }

    private function findFileIdBySha256(string $sha256): int
    {
        $row = $this->findActiveDuplicateBySha256($sha256);

        return (int)($row['file_id'] ?? 0);
    }

    /**
     * Only original files belonging to an active liability or DocScan are import duplicates.
     *
     * @return array<string, mixed>|null
     */
    private function findActiveDuplicateBySha256(string $sha256): ?array
    {
        if (!$this->columnExists('datei_version', 'sha256')) {
            return null;
        }

        try {
            $row = $this->app->DB->SelectRow(
                'SELECT `datei_version`.`datei` AS `file_id`, `verbindlichkeit`.`id` AS `liability_id`'
                . ' FROM `datei_version`'
                . ' INNER JOIN `datei` ON `datei`.`id` = `datei_version`.`datei`'
                . ' INNER JOIN `datei_stichwoerter` ON `datei_stichwoerter`.`datei` = `datei`.`id`'
                . " LEFT JOIN `verbindlichkeit` ON `datei_stichwoerter`.`objekt` = 'Verbindlichkeit'"
                . ' AND `verbindlichkeit`.`id` = `datei_stichwoerter`.`parameter`'
                . " AND `verbindlichkeit`.`status` <> 'storniert'"
                . " WHERE `datei_version`.`sha256` = '" . $this->app->DB->real_escape_string($sha256) . "'"
                . ' AND `datei`.`geloescht` = 0'
                . " AND (`datei_stichwoerter`.`objekt` = 'DocScan' OR `verbindlichkeit`.`id` IS NOT NULL)"
                . ' ORDER BY `datei_version`.`id` DESC,'
                . ' CASE WHEN `verbindlichkeit`.`id` IS NOT NULL THEN 0 ELSE 1 END ASC LIMIT 1'
            );
        } catch (Throwable $e) {
            return null;
        }

        return !empty($row) && (int)($row['file_id'] ?? 0) > 0 ? $row : null;
    }

    private function isFileLinkedToLiabilityBySha256(string $sha256, int $liabilityId): bool
    {
        if ($liabilityId <= 0 || !$this->columnExists('datei_version', 'sha256')) {
            return false;
        }

        try {
            $row = $this->app->DB->SelectRow(
                'SELECT `datei_version`.`datei` AS `file_id` FROM `datei_version`'
                . ' INNER JOIN `datei` ON `datei`.`id` = `datei_version`.`datei`'
                . ' INNER JOIN `datei_stichwoerter` ON `datei_stichwoerter`.`datei` = `datei`.`id`'
                . " WHERE `datei_version`.`sha256` = '" . $this->app->DB->real_escape_string($sha256) . "'"
                . ' AND `datei`.`geloescht` = 0'
                . " AND `datei_stichwoerter`.`objekt` = 'Verbindlichkeit'"
                . ' AND `datei_stichwoerter`.`parameter` = ' . $liabilityId
                . ' ORDER BY `datei_version`.`id` DESC LIMIT 1'
            );
        } catch (Throwable $e) {
            return false;
        }

        return !empty($row) && (int)($row['file_id'] ?? 0) > 0;
    }

    private function saveFileSha256(int $fileId, string $sha256): void
    {
        if ($fileId <= 0 || !$this->columnExists('datei_version', 'sha256')) {
            return;
        }

        try {
            $this->app->DB->Update(
                "UPDATE `datei_version` SET `sha256` = '"
                . $this->app->DB->real_escape_string($sha256)
                . "' WHERE `datei` = " . $fileId
                . ' ORDER BY `version` DESC, `id` DESC LIMIT 1'
            );
        } catch (Throwable $e) {
            // Older installations may not have the hash column yet.
        }
    }

    private function columnExists(string $table, string $column): bool
    {
        $cacheKey = $table . '.' . $column;
        if (array_key_exists($cacheKey, $this->columnExistsCache)) {
            return $this->columnExistsCache[$cacheKey];
        }
        if (preg_match('/^[a-z0-9_]+$/i', $table) !== 1 || preg_match('/^[a-z0-9_]+$/i', $column) !== 1) {
            return false;
        }

        try {
            $rows = $this->app->DB->SelectArr(
                'SHOW COLUMNS FROM `' . $table . "` LIKE '"
                . $this->app->DB->real_escape_string($column) . "'"
            );
            $this->columnExistsCache[$cacheKey] = !empty($rows);
        } catch (Throwable $e) {
            $this->columnExistsCache[$cacheKey] = false;
        }

        return $this->columnExistsCache[$cacheKey];
    }

    private function isPdf(string $content, string $filename): bool
    {
        if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === 'pdf') {
            return true;
        }

        return strpos(substr($content, 0, 1024), '%PDF-') !== false;
    }

    private function isXml(string $content, string $filename): bool
    {
        if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === 'xml') {
            return true;
        }

        return preg_match(
            '/^\s*(?:\xEF\xBB\xBF)?<(?:\?xml\b|[A-Za-z_][\w:.-]*(?:\s|>))/s',
            substr($content, 0, 4096)
        ) === 1;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function createDocscanFile(
        string $content,
        string $filename,
        array $context,
        string $sha256,
        string $description = ''
    ): int
    {
        $fileId = (int)$this->app->erp->CreateDatei(
            $this->cleanFilename($filename),
            'E-Rechnung-Eingang (DocScan)',
            $description !== '' ? $description : 'Nicht als E-Rechnung erkanntes PDF; SHA-256: ' . $sha256,
            '',
            $content,
            (string)$context['ersteller'],
            false,
            '',
            true,
            true
        );
        if ($fileId <= 0) {
            throw new RuntimeException('Datei konnte nicht im DMS angelegt werden.');
        }
        $this->verifyStoredFile($fileId, $content, $sha256);

        $this->app->DB->Insert(
            'INSERT INTO `docscan` (`id`, `datei`, `kategorie`) VALUES (NULL, ' . $fileId . ', NULL)'
        );
        $docscanId = (int)$this->app->DB->GetInsertID();
        $this->app->erp->AddDateiStichwort($fileId, 'Sonstige', 'DocScan', $docscanId);

        return $fileId;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function createLiabilityFile(
        string $content,
        string $filename,
        int $liabilityId,
        string $subject,
        string $title,
        string $description,
        string $number,
        array $context
    ): int {
        $fileId = (int)$this->app->erp->CreateDateiWithStichwort(
            $this->cleanFilename($filename),
            $title,
            $description,
            $number,
            $content,
            (string)$context['ersteller'],
            $subject,
            'Verbindlichkeit',
            $liabilityId,
            '',
            false,
            true,
            -1,
            true
        );
        if ($fileId <= 0) {
            throw new RuntimeException('Originaldatei konnte nicht im DMS angelegt werden.');
        }
        $this->verifyStoredFile($fileId, $content, hash('sha256', $content));

        return $fileId;
    }

    private function verifyStoredFile(int $fileId, string $content, string $sha256): void
    {
        $storedBytes = null;
        try {
            if (method_exists($this->app->erp, 'GetDatei')) {
                $storedBytes = $this->app->erp->GetDatei($fileId);
            }
            if (!is_string($storedBytes) && method_exists($this->app->erp, 'GetDateiPfad')) {
                $path = $this->app->erp->GetDateiPfad($fileId);
                if (is_string($path) && $path !== '' && is_file($path) && is_readable($path)) {
                    $storedBytes = @file_get_contents($path);
                }
            }
        } catch (Throwable $e) {
            $this->cleanupFailedStoredFile($fileId);
            throw new RuntimeException(
                'DMS-Integritaetspruefung fehlgeschlagen: archivierte Datei konnte nicht gelesen werden.',
                0,
                $e
            );
        }

        if (!is_string($storedBytes) || $storedBytes === ''
            || strlen($storedBytes) !== strlen($content)
            || !hash_equals($sha256, hash('sha256', $storedBytes))) {
            $this->cleanupFailedStoredFile($fileId);
            throw new RuntimeException(
                'DMS-Integritaetspruefung fehlgeschlagen: gespeicherte Laenge oder SHA-256 weicht vom Original ab.'
            );
        }
    }

    private function cleanupFailedStoredFile(int $fileId): void
    {
        if ($fileId <= 0) {
            return;
        }
        try {
            $this->app->DB->Update(
                'UPDATE `datei` SET `geloescht` = 1 WHERE `id` = ' . $fileId . ' LIMIT 1'
            );
            $this->app->DB->Delete(
                'DELETE FROM `datei_stichwoerter` WHERE `datei` = ' . $fileId
            );
        } catch (Throwable $cleanupError) {
            // Do not mask the primary DMS integrity exception
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function shouldArchiveEml(array $context): bool
    {
        return !empty($context['save_eml'])
            && isset($context['eml_content'])
            && (string)$context['eml_content'] !== '';
    }

    /**
     * @param array<string, mixed> $context
     */
    private function archiveEml(string $filename, int $liabilityId, string $number, array $context): int
    {
        $emlContent = (string)$context['eml_content'];
        $emlSha256 = hash('sha256', $emlContent);
        $emlFilename = pathinfo($this->cleanFilename($filename), PATHINFO_FILENAME);
        if ($emlFilename === '') {
            $emlFilename = 'erechnung_' . $liabilityId;
        }
        $fileId = $this->createLiabilityFile(
            $emlContent,
            $emlFilename . '.eml',
            $liabilityId,
            'Sonstige',
            'Original-E-Mail zur E-Rechnung',
            'Unveraenderte Original-E-Mail zum E-Rechnung-Import; SHA-256: ' . $emlSha256,
            $number,
            $context
        );
        $this->saveFileSha256($fileId, $emlSha256);

        return $fileId;
    }

    /**
     * @param array<string, mixed> $parsed
     */
    private function buildFileDescription(array $parsed, string $sha256): string
    {
        return 'Unveraendert archivierte Originaldatei; Format: '
            . $this->stringValue($parsed['format'] ?? '') . '; SHA-256: ' . $sha256;
    }

    private function cleanFilename(string $filename): string
    {
        $filename = basename(str_replace("\0", '', $filename));
        $filename = trim($filename);

        return $filename !== '' ? $filename : 'e-rechnung.xml';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findLiabilityBySupplierAndInvoice(int $adresseId, string $invoiceNumber): ?array
    {
        if ($adresseId <= 0 || $invoiceNumber === '') {
            return null;
        }

        $escapedNumber = $this->app->DB->real_escape_string($invoiceNumber);
        $row = $this->app->DB->SelectRow(
            'SELECT `id`, `adresse`, `rechnung`, `status` FROM `verbindlichkeit`'
            . ' WHERE `adresse` = ' . $adresseId
            . " AND `rechnung` = '" . $escapedNumber . "'"
            . " AND `status` <> 'storniert' ORDER BY `id` DESC LIMIT 1"
        );

        return !empty($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $parsed
     */
    private function matchSupplierId(array $parsed): int
    {
        $seller = isset($parsed['seller']) && is_array($parsed['seller']) ? $parsed['seller'] : [];
        $vatId = $this->stringValue($seller['vat_id'] ?? '');
        $iban = $this->stringValue($seller['iban'] ?? '');
        $email = trim($this->stringValue($seller['email'] ?? ''));
        $name = trim($this->stringValue($seller['name'] ?? ''));

        $normalisedVatId = $this->normaliseIdentifier($vatId);
        $normalisedIban = $this->normaliseIdentifier($iban);
        $conditions = [];
        if ($normalisedVatId !== '') {
            $conditions[] = $this->normalisedColumnSql('ustid') . " = '"
                . $this->app->DB->real_escape_string($normalisedVatId) . "'";
        }
        if ($normalisedIban !== '') {
            $conditions[] = $this->normalisedColumnSql('iban') . " = '"
                . $this->app->DB->real_escape_string($normalisedIban) . "'";
        }
        if ($email !== '') {
            $conditions[] = "LOWER(TRIM(`email`)) = '"
                . $this->app->DB->real_escape_string(strtolower($email)) . "'";
        }
        if ($name !== '') {
            $conditions[] = "`name` = '" . $this->app->DB->real_escape_string($name) . "'";
        }
        if (empty($conditions)) {
            return 0;
        }

        $rows = $this->app->DB->SelectArr(
            'SELECT `id`, `ustid`, `iban`, `email`, `name` FROM `adresse`'
            . ' WHERE `geloescht` = 0 AND (' . implode(' OR ', $conditions) . ') ORDER BY `id` ASC'
        );
        if (empty($rows)) {
            return 0;
        }

        $matchers = [
            static function (array $row) use ($normalisedVatId): bool {
                return $normalisedVatId !== ''
                    && IncomingEInvoiceImportService::normaliseIdentifier((string)($row['ustid'] ?? '')) === $normalisedVatId;
            },
            static function (array $row) use ($normalisedIban): bool {
                return $normalisedIban !== ''
                    && IncomingEInvoiceImportService::normaliseIdentifier((string)($row['iban'] ?? '')) === $normalisedIban;
            },
            function (array $row) use ($email): bool {
                return $email !== ''
                    && strtolower(trim((string)($row['email'] ?? ''))) === strtolower($email);
            },
            static function (array $row) use ($name): bool {
                return $name !== '' && trim((string)($row['name'] ?? '')) === $name;
            },
        ];

        foreach ($matchers as $matcher) {
            foreach ($rows as $row) {
                if ($matcher($row)) {
                    return (int)$row['id'];
                }
            }
        }

        return 0;
    }

    private static function normaliseIdentifier(string $value): string
    {
        return (string)preg_replace('/[^A-Z0-9]/', '', strtoupper($value));
    }

    private function normalisedColumnSql(string $column): string
    {
        $expression = 'UPPER(TRIM(`' . $column . '`))';
        foreach ([' ', '-', '.', '/'] as $character) {
            $expression = "REPLACE(" . $expression . ", '" . $character . "', '')";
        }

        return $expression;
    }

    private function matchOrderId(string $orderReference, int $adresseId): int
    {
        if ($orderReference === '') {
            return 0;
        }

        $rows = $this->app->DB->SelectArr(
            'SELECT `id`, `adresse` FROM `bestellung` WHERE `belegnr` = \''
            . $this->app->DB->real_escape_string($orderReference) . '\' ORDER BY `id` ASC'
        );
        if (empty($rows)) {
            return 0;
        }
        if ($adresseId > 0) {
            foreach ($rows as $row) {
                if ((int)($row['adresse'] ?? 0) === $adresseId) {
                    return (int)$row['id'];
                }
            }
        }

        return (int)$rows[0]['id'];
    }

    /**
     * @param array<int, array<string, mixed>> $breakdown
     * @return array<string, float|int>
     */
    private function calculateTaxBuckets(array $breakdown): array
    {
        $positiveRates = [];
        $hasStandardRate = false;
        foreach ($breakdown as $tax) {
            $rate = $this->floatValue($tax['rate'] ?? 0);
            if ($rate > 0) {
                $positiveRates[] = $rate;
                if ($rate >= 15.0) {
                    $hasStandardRate = true;
                }
            }
        }

        $normalRate = 0.0;
        $reducedRate = 0.0;
        if (!empty($positiveRates)) {
            $normalRate = max($positiveRates);
            $reducedCandidates = array_filter(
                $positiveRates,
                static function (float $rate) use ($normalRate, $hasStandardRate): bool {
                    return $rate > 0 && ($hasStandardRate ? $rate < 15.0 : $rate < $normalRate);
                }
            );
            if (!empty($reducedCandidates)) {
                $reducedRate = max($reducedCandidates);
            }
        }

        $normalSum = 0.0;
        $reducedSum = 0.0;
        $allZero = !empty($breakdown);
        $allExemptCategories = !empty($breakdown);
        $exemptCategories = ['K', 'G', 'E', 'AE'];
        foreach ($breakdown as $tax) {
            $rate = $this->floatValue($tax['rate'] ?? 0);
            $taxableAmount = $this->floatValue($tax['taxable_amount'] ?? 0);
            if ($rate != 0.0) {
                $allZero = false;
            }
            $category = strtoupper($this->stringValue($tax['category'] ?? ''));
            if (!in_array($category, $exemptCategories, true)) {
                $allExemptCategories = false;
            }

            if ($rate > 0) {
                $isNormal = $hasStandardRate ? $rate >= 15.0 : abs($rate - $normalRate) < 0.000001;
                if ($isNormal) {
                    $normalSum += $taxableAmount;
                } else {
                    $reducedSum += $taxableAmount;
                }
            }
        }

        return [
            'steuersatz_normal' => $normalRate,
            'summenormal' => round($normalSum, 2),
            'steuersatz_ermaessigt' => $reducedRate,
            'summeermaessigt' => round($reducedSum, 2),
            'ust_befreit' => $allZero && $allExemptCategories ? 1 : 0,
        ];
    }

    /**
     * @param array<string, mixed> $parsed
     * @param array<string, mixed> $context
     */
    private function buildAuditNote(array $parsed, array $context): string
    {
        $sha256 = $this->stringValue($context['_sha256'] ?? $parsed['sha256'] ?? '');
        $parts = [
            'GoBD E-Rechnung-Import',
            'Format: ' . $this->stringValue($parsed['format'] ?? ''),
            'SHA-256: ' . $sha256,
        ];
        if (!empty($parsed['xml_sha256'])) {
            $parts[] = 'XML-SHA-256: ' . $this->stringValue($parsed['xml_sha256']);
        }
        if (!empty($parsed['xml_filename'])) {
            $parts[] = 'XML-Datei: ' . $this->stringValue($parsed['xml_filename']);
        }
        if (!empty($context['sender_email'])) {
            $parts[] = 'Absender: ' . $this->singleLine($context['sender_email']);
        }
        if (!empty($context['message_id'])) {
            $parts[] = 'Message-ID: ' . $this->singleLine($context['message_id']);
        }
        if (!empty($context['subject'])) {
            $parts[] = 'Betreff: ' . $this->singleLine($context['subject']);
        }

        return implode('; ', $parts) . '.';
    }

    /**
     * @param mixed $value
     */
    private function singleLine($value): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', $this->stringValue($value)));
    }

    private function normaliseDate(string $date, string $fallback): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return $fallback;
        }
        $dateTime = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($dateTime === false || $dateTime->format('Y-m-d') !== $date) {
            return $fallback;
        }

        return $date;
    }

    /**
     * @param mixed $value
     */
    private function stringValue($value): string
    {
        return is_scalar($value) ? trim((string)$value) : '';
    }

    private function appendKlaergrund(string $klaergrund, string $reason): string
    {
        return $klaergrund !== '' ? $klaergrund . ' ' . $reason : $reason;
    }

    /**
     * @param mixed $value
     */
    private function nullableFloatValue($value): ?float
    {
        if ($value === null || !is_numeric($value)) {
            return null;
        }
        $number = (float)$value;

        return is_finite($number) ? $number : null;
    }

    /**
     * @param mixed $value
     */
    private function floatValue($value): float
    {
        $number = is_numeric($value) ? (float)$value : 0.0;

        return is_finite($number) ? $number : 0.0;
    }

    private function formatNumber(float $value): string
    {
        $formatted = rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');

        return $formatted === '' || $formatted === '-0' ? '0' : $formatted;
    }
}
