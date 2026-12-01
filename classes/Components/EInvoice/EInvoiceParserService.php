<?php

namespace Xentral\Components\EInvoice;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

/**
 * Small dependency-free parser for UBL and UN/CEFACT electronic invoices.
 */
class EInvoiceParserService
{
    private const UBL_INVOICE = 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2';
    private const UBL_CREDIT_NOTE = 'urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2';
    private const CII = 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100';
    private const MAX_DECOMPRESSED_BYTES = 20971520; // 20 MiB cap against decompression bombs

    public function parseContent(string $content, string $filename = ''): ?array
    {
        if (strncmp($content, '%PDF-', 5) === 0) {
            $embedded = $this->extractXmlFromPdf($content);
            if ($embedded === null) {
                return null;
            }
            return $this->parseXml($embedded['xml'], $embedded['filename'], hash('sha256', $content), 'zugferd_pdf');
        }

        return $this->parseXml($content, $filename, hash('sha256', $content));
    }

    public function parseFile(string $filePath): ?array
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            return null;
        }
        $content = @file_get_contents($filePath);
        if (!is_string($content)) {
            return null;
        }
        return $this->parseContent($content, basename($filePath));
    }

    /**
     * Extracts likely invoice XML files from a PDF's embedded-file streams.
     *
     * @return array{xml:string,filename:string}|null
     */
    public function extractXmlFromPdf(string $pdfContent): ?array
    {
        if (strncmp($pdfContent, '%PDF-', 5) !== 0) {
            return null;
        }

        $objects = $this->pdfObjects($pdfContent);
        $linkedCandidates = [];
        $linkedStreams = [];

        foreach ($objects as $objectNumber => $object) {
            $filespec = $object['dictionary'];
            $embeddedFiles = $this->pdfDictionaryValue($filespec, 'EF');
            if ($embeddedFiles === null && preg_match('/\/Type\s*\/Filespec\b/i', $filespec) !== 1) {
                continue;
            }
            $rawEmbeddedFiles = $embeddedFiles;
            if (preg_match('/^\s*(\d+)\s+\d+\s+R\b/', (string)$embeddedFiles, $reference)) {
                $filespecObject = $objects[(int)$reference[1]] ?? null;
                $embeddedFiles = $filespecObject === null
                    ? null
                    : $this->pdfDictionaryValue($filespecObject['dictionary'], 'EF');
            }
            if ($embeddedFiles === null) {
                continue;
            }

            $fileDictionary = trim($embeddedFiles);
            $filenameDictionary = $rawEmbeddedFiles === null
                ? $filespec
                : str_replace($rawEmbeddedFiles, '', $filespec);
            foreach (['UF', 'F'] as $key) {
                $filenameToken = $this->pdfDictionaryValue($filenameDictionary, $key);
                $targetReference = $this->pdfDictionaryValue($fileDictionary, $key);
                if ($targetReference === null && $key === 'UF') {
                    $targetReference = $this->pdfDictionaryValue($fileDictionary, 'F');
                }
                if ($targetReference === null
                    || preg_match('/^\s*(\d+)\s+\d+\s+R\b/', $targetReference, $reference) !== 1) {
                    continue;
                }
                $filename = $this->decodePdfString($filenameToken ?? '');
                $targetNumber = (int)$reference[1];
                $target = $objects[$targetNumber] ?? null;
                if ($filename === '' || $target === null || $target['stream'] === null) {
                    continue;
                }
                $decoded = $this->decodePdfStream($target['dictionary'], $target['stream']);
                if ($decoded === null || !$this->looksLikeXml($decoded)) {
                    continue;
                }
                $linkedStreams[$targetNumber] = true;
                $linkedCandidates[] = [
                    'xml' => $decoded,
                    'filename' => basename(str_replace('\\', '/', $filename)),
                    'score' => self::filenameScore($filename),
                ];
            }
        }

        usort($linkedCandidates, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
        foreach ($linkedCandidates as $candidate) {
            if ($this->parseXml($candidate['xml'], $candidate['filename'], '', null) !== null) {
                return ['xml' => $candidate['xml'], 'filename' => $candidate['filename']];
            }
        }

        // Only use unlinked streams as a fallback, and still require an actual supported invoice.
        foreach ($objects as $objectNumber => $object) {
            if ($object['stream'] === null || isset($linkedStreams[$objectNumber])) {
                continue;
            }
            $decoded = $this->decodePdfStream($object['dictionary'], $object['stream']);
            if ($decoded === null || !$this->looksLikeXml($decoded)) {
                continue;
            }
            if ($this->parseXml($decoded, '', '', null) !== null) {
                return ['xml' => $decoded, 'filename' => ''];
            }
        }
        return null;
    }

    private static function filenameScore(string $filename): int
    {
        $lower = strtolower(basename(str_replace('\\', '/', $filename)));
        foreach (['factur-x.xml', 'zugferd-invoice.xml', 'xrechnung.xml', 'zugferd.xml'] as $priority => $known) {
            if ($lower === $known) {
                return 100 - $priority;
            }
        }
        return $filename !== '' ? 1 : 0;
    }

    private function parseXml(string $xml, string $filename, string $contentHash, ?string $forcedFormat = null): ?array
    {
        if ($xml === '' || preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', $xml)) {
            return null;
        }
        if (!class_exists(DOMDocument::class)) {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $dom->resolveExternals = false;
        $dom->substituteEntities = false;
        $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        // Reject any DOCTYPE / ENTITY declaration regardless of encoding (UTF-8, UTF-16, UTF-32)
        if (!$loaded || $dom->doctype !== null || !$dom->documentElement instanceof DOMElement) {
            return null;
        }

        $root = $dom->documentElement;
        $namespace = $root->namespaceURI ?? '';
        if ($namespace === self::UBL_INVOICE && $root->localName === 'Invoice') {
            $format = 'ubl_invoice';
            $data = $this->parseUbl($root, false);
        } elseif ($namespace === self::UBL_CREDIT_NOTE && $root->localName === 'CreditNote') {
            $format = 'ubl_creditnote';
            $data = $this->parseUbl($root, true);
        } elseif ($namespace === self::CII && $root->localName === 'CrossIndustryInvoice') {
            $format = 'cii';
            $data = $this->parseCii($root);
        } else {
            return null;
        }

        return [
            'format' => $forcedFormat ?? $format,
            'xml_filename' => $filename,
            'raw_xml' => $xml,
            'sha256' => $contentHash !== '' ? $contentHash : hash('sha256', $xml),
            'xml_sha256' => hash('sha256', $xml),
            'profile' => $data['profile'],
            'document' => $data['document'],
            'seller' => $data['seller'],
            'buyer' => $data['buyer'],
            'totals' => $data['totals'],
            'tax_breakdown' => $data['tax_breakdown'],
            'skonto' => $data['skonto'],
            'lines' => $data['lines'],
            'missing_fields' => $this->missingFields($data['document'], $data['totals']),
        ];
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, mixed> $totals
     * @return string[]
     */
    private function missingFields(array $document, array $totals): array
    {
        $missing = [];
        foreach (['invoice_number', 'issue_date', 'currency'] as $field) {
            if (($document[$field] ?? '') === '') {
                $missing[] = $field;
            }
        }
        if (($totals['payable_amount'] ?? null) === null) {
            $missing[] = 'payable_amount';
        }
        return $missing;
    }

    private function parseUbl(DOMElement $root, bool $creditNote): array
    {
        $document = [
            'invoice_number' => $this->text($root, 'ID'),
            'issue_date' => $this->date($this->text($root, 'IssueDate')),
            'due_date' => $this->date($this->text($root, 'DueDate')),
            'type_code' => $this->text($root, $creditNote ? 'CreditNoteTypeCode' : 'InvoiceTypeCode'),
            'currency' => $this->text($root, 'DocumentCurrencyCode'),
            'buyer_reference' => $this->text($root, 'BuyerReference'),
            'order_reference' => $this->text($this->child($root, 'OrderReference'), 'ID'),
            'payment_terms' => $this->text($this->child($root, 'PaymentTerms'), 'Note'),
            'notes' => $this->texts($root, 'Note'),
        ];
        $seller = $this->party($this->child($this->child($root, 'AccountingSupplierParty'), 'Party'), true);
        $paymentMeans = $this->child($root, 'PaymentMeans');
        $account = $this->child($paymentMeans, 'PayeeFinancialAccount');
        $seller['iban'] = $this->text($account, 'ID');
        $seller['account_name'] = $this->text($account, 'Name');
        $seller['bic'] = $this->text($this->child($account, 'FinancialInstitutionBranch'), 'ID');
        $buyer = $this->party($this->child($this->child($root, 'AccountingCustomerParty'), 'Party'), false);

        $legal = $this->child($root, 'LegalMonetaryTotal');
        $taxTotal = $this->nullableNumber($this->text($this->child($root, 'TaxTotal'), 'TaxAmount'));
        $taxInclusive = $this->nullableNumber($this->text($legal, 'TaxInclusiveAmount'));
        $payable = $this->nullableNumber($this->text($legal, 'PayableAmount'));
        $totals = [
            'line_extension_amount' => $this->number($this->text($legal, 'LineExtensionAmount')),
            'tax_exclusive_amount' => $this->nullableNumber($this->text($legal, 'TaxExclusiveAmount')),
            'tax_total' => $taxTotal,
            'tax_total_amount' => $taxTotal,
            'tax_inclusive_amount' => $taxInclusive,
            'prepaid_amount' => $this->number($this->text($legal, 'PrepaidAmount')),
            'payable_amount' => $payable ?? $taxInclusive,
        ];
        $breakdown = [];
        foreach ($this->children($this->child($root, 'TaxTotal'), 'TaxSubtotal') as $subtotal) {
            $category = $this->child($subtotal, 'TaxCategory');
            $breakdown[] = [
                'category' => $this->text($category, 'ID'),
                'rate' => $this->number($this->text($category, 'Percent')),
                'taxable_amount' => $this->number($this->text($subtotal, 'TaxableAmount')),
                'tax_amount' => $this->number($this->text($subtotal, 'TaxAmount')),
                'exemption_reason' => $this->text($category, 'TaxExemptionReason'),
            ];
        }

        $lines = [];
        foreach ($this->children($root, $creditNote ? 'CreditNoteLine' : 'InvoiceLine') as $line) {
            $item = $this->child($line, 'Item');
            $price = $this->child($line, 'Price');
            $lines[] = [
                'id' => $this->text($line, 'ID'),
                'name' => $this->text($item, 'Name'),
                'description' => $this->text($item, 'Description'),
                'seller_item_id' => $this->text($this->child($item, 'SellersItemIdentification'), 'ID'),
                'ean' => $this->text($this->child($item, 'StandardItemIdentification'), 'ID'),
                'quantity' => $this->number($this->text($line, $creditNote ? 'CreditedQuantity' : 'InvoicedQuantity')),
                'unit_code' => $this->attribute($this->child($line, $creditNote ? 'CreditedQuantity' : 'InvoicedQuantity'), 'unitCode'),
                'unit_price' => $this->number($this->text($price, 'PriceAmount')),
                'line_net_amount' => $this->number($this->text($line, 'LineExtensionAmount')),
                'tax_rate' => $this->number($this->text($this->child($item, 'ClassifiedTaxCategory'), 'Percent')),
                'tax_category' => $this->text($this->child($item, 'ClassifiedTaxCategory'), 'ID'),
            ];
        }

        $terms = $document['payment_terms'];
        $allNotes = $terms . "\n" . implode("\n", $document['notes']);
        $skonto = $this->parseSkonto($allNotes, $document['issue_date']);
        if ($skonto['due_date'] !== '' && $document['due_date'] === '') {
            $document['due_date'] = $skonto['due_date'];
        }

        return [
            'profile' => [
                'customization_id' => $this->text($root, 'CustomizationID'),
                'profile_id' => $this->text($root, 'ProfileID'),
            ],
            'document' => $document,
            'seller' => $seller,
            'buyer' => $buyer,
            'totals' => $totals,
            'tax_breakdown' => $breakdown,
            'skonto' => $skonto,
            'lines' => $lines,
        ];
    }

    private function parseCii(DOMElement $root): array
    {
        $exchanged = $this->child($root, 'ExchangedDocument');
        $transaction = $this->child($root, 'SupplyChainTradeTransaction');
        $agreement = $this->child($transaction, 'ApplicableHeaderTradeAgreement');
        $delivery = $this->child($transaction, 'ApplicableHeaderTradeDelivery');
        $settlement = $this->child($transaction, 'ApplicableHeaderTradeSettlement');
        $documentDate = $this->child($exchanged, 'IssueDateTime');
        $dateString = $this->child($documentDate, 'DateTimeString');
        $issueDate = $this->date($this->text($dateString), $this->attribute($dateString, 'format'));
        $due = $this->text($this->child($settlement, 'DueDateDateTime'));
        if ($due === '') {
            $due = $this->text($this->child($this->child($settlement, 'SpecifiedTradePaymentTerms'), 'DueDateDateTime'));
        }

        $document = [
            'invoice_number' => $this->text($exchanged, 'ID'),
            'issue_date' => $issueDate,
            'due_date' => $this->date($due),
            'type_code' => $this->text($exchanged, 'TypeCode'),
            'currency' => $this->text($settlement, 'InvoiceCurrencyCode'),
            'buyer_reference' => $this->text($agreement, 'BuyerReference'),
            'order_reference' => $this->text($this->child($agreement, 'BuyerOrderReferencedDocument'), 'IssuerAssignedID'),
            'payment_terms' => $this->text($this->child($settlement, 'SpecifiedTradePaymentTerms'), 'Description'),
            'notes' => $this->ciiNotes($exchanged),
        ];
        $seller = $this->ciiParty($this->child($agreement, 'SellerTradeParty'), true);
        $buyer = $this->ciiParty($this->child($agreement, 'BuyerTradeParty'), false);
        $paymentMeans = $this->child($settlement, 'SpecifiedTradeSettlementPaymentMeans');
        $payee = $this->child($paymentMeans, 'PayeePartyCreditorFinancialAccount');
        $seller['iban'] = $this->text($payee, 'IBANID');
        $seller['account_name'] = $this->text($payee, 'AccountName');
        $seller['bic'] = $this->text($this->child($paymentMeans, 'PayeeSpecifiedCreditorFinancialInstitution'), 'BICID');

        $monetary = $this->child($settlement, 'SpecifiedTradeSettlementHeaderMonetarySummation');
        $taxTotal = null;
        $breakdown = [];
        foreach ($this->children($settlement, 'ApplicableTradeTax') as $tax) {
            $taxAmount = $this->number($this->text($tax, 'CalculatedAmount'));
            if ($this->text($tax, 'CalculatedAmount') !== '') {
                $taxTotal = ($taxTotal ?? 0.0) + $taxAmount;
            }
            $breakdown[] = [
                'category' => $this->text($tax, 'CategoryCode'),
                'rate' => $this->number($this->text($tax, 'RateApplicablePercent')),
                'taxable_amount' => $this->number($this->text($tax, 'BasisAmount')),
                'tax_amount' => $taxAmount,
                'exemption_reason' => $this->text($tax, 'ExemptionReason'),
            ];
        }
        $taxSummation = $this->nullableNumber($this->text($monetary, 'TaxTotalAmount'));
        if ($taxSummation !== null) {
            $taxTotal = $taxSummation;
        }
        $taxInclusive = $this->nullableNumber($this->text($monetary, 'GrandTotalAmount'));
        $payable = $this->nullableNumber($this->text($monetary, 'DuePayableAmount'));
        $totals = [
            'line_extension_amount' => $this->number($this->text($monetary, 'LineTotalAmount')),
            'tax_exclusive_amount' => $this->nullableNumber($this->text($monetary, 'TaxBasisTotalAmount')),
            'tax_total' => $taxTotal,
            'tax_total_amount' => $taxTotal,
            'tax_inclusive_amount' => $taxInclusive,
            'prepaid_amount' => $this->number($this->text($monetary, 'TotalPrepaidAmount')),
            'payable_amount' => $payable ?? $taxInclusive,
        ];

        $lines = [];
        foreach ($this->children($transaction, 'IncludedSupplyChainTradeLineItem') as $line) {
            $product = $this->child($line, 'SpecifiedTradeProduct');
            $lineAgreement = $this->child($line, 'SpecifiedLineTradeAgreement');
            $lineDelivery = $this->child($line, 'SpecifiedLineTradeDelivery');
            $lineSettlement = $this->child($line, 'SpecifiedLineTradeSettlement');
            $price = $this->child($this->child($lineAgreement, 'NetPriceProductTradePrice'), 'ChargeAmount');
            $lineTax = $this->child($lineSettlement, 'ApplicableTradeTax');
            $lines[] = [
                'id' => $this->text($this->child($line, 'AssociatedDocumentLineDocument'), 'LineID'),
                'name' => $this->text($product, 'Name'),
                'description' => $this->text($product, 'Description'),
                'seller_item_id' => $this->text($this->child($product, 'SellerAssignedID')),
                'ean' => $this->text($this->child($product, 'GlobalID')),
                'quantity' => $this->number($this->text($lineDelivery, 'BilledQuantity')),
                'unit_code' => $this->attribute($this->child($lineDelivery, 'BilledQuantity'), 'unitCode'),
                'unit_price' => $this->number($this->text($price)),
                'line_net_amount' => $this->number($this->text($this->child($lineSettlement, 'SpecifiedTradeSettlementLineMonetarySummation'), 'LineTotalAmount')),
                'tax_rate' => $this->number($this->text($lineTax, 'RateApplicablePercent')),
                'tax_category' => $this->text($lineTax, 'CategoryCode'),
            ];
        }

        $terms = $document['payment_terms'];
        $skonto = $this->parseSkonto($terms . "\n" . implode("\n", $document['notes']), $issueDate);
        if ($skonto['due_date'] !== '' && $document['due_date'] === '') {
            $document['due_date'] = $skonto['due_date'];
        }
        return [
            'profile' => [
                'customization_id' => $this->text($this->child($this->child($root, 'ExchangedDocumentContext'), 'GuidelineSpecifiedDocumentContextParameter'), 'ID'),
                'profile_id' => '',
            ],
            'document' => $document,
            'seller' => $seller,
            'buyer' => $buyer,
            'totals' => $totals,
            'tax_breakdown' => $breakdown,
            'skonto' => $skonto,
            'lines' => $lines,
        ];
    }

    private function ciiParty(?DOMNode $party, bool $seller): array
    {
        $address = $this->child($party, 'PostalTradeAddress');
        $contact = $this->child($party, 'DefinedTradeContact');
        $taxId = '';
        $taxNumber = '';
        foreach ($this->children($party, 'SpecifiedTaxRegistration') as $registration) {
            $scheme = strtolower(trim($this->attribute($this->child($registration, 'ID'), 'schemeID')));
            $value = $this->text($registration, 'ID');
            if (in_array($scheme, ['va', 'vat', 'ust'], true)
                || strpos($scheme, 'vat') !== false
                || strpos($scheme, 'ust') !== false) {
                $taxId = $value;
            } elseif ($scheme === 'fc') {
                $taxNumber = $value;
            } elseif ($scheme === '' && $taxId === '') {
                // Preserve the historical behavior for registrations without a scheme ID.
                $taxId = $value;
            }
        }
        $result = [
            'name' => $this->text($party, 'Name'),
            'street' => $this->text($address, 'LineOne'),
            'zip' => $this->text($address, 'PostcodeCode'),
            'city' => $this->text($address, 'CityName'),
            'country' => $this->text($this->child($address, 'CountryID')),
            'vat_id' => $taxId,
        ];
        if ($seller) {
            $result += [
                'tax_number' => $taxNumber,
                'email' => $this->text($this->child($contact, 'EmailURIUniversalCommunication'), 'URIID'),
                'phone' => $this->text($this->child($contact, 'TelephoneUniversalCommunication'), 'CompleteNumber'),
                'iban' => '',
                'bic' => '',
                'account_name' => '',
            ];
        } else {
            $result['customer_number'] = $this->text($party, 'ID');
        }
        return $result;
    }

    private function ciiNotes(?DOMNode $document): array
    {
        $notes = [];
        foreach ($this->children($document, 'IncludedNote') as $node) {
            $value = $this->text($node, 'Content');
            if ($value !== '') {
                $notes[] = $value;
            }
        }
        return $notes;
    }

    private function party(?DOMNode $party, bool $seller): array
    {
        $address = $this->child($party, 'PostalAddress');
        $result = [
            'name' => $this->text($this->child($party, 'PartyName'), 'Name'),
            'street' => $this->text($address, 'StreetName'),
            'zip' => $this->text($address, 'PostalZone'),
            'city' => $this->text($address, 'CityName'),
            'country' => $this->text($this->child($address, 'Country'), 'IdentificationCode'),
            'vat_id' => $this->text($this->child($party, 'PartyTaxScheme'), 'CompanyID'),
        ];
        if ($seller) {
            $financial = $this->child($this->child($party, 'PartyLegalEntity'), 'CompanyID');
            $contact = $this->child($party, 'Contact');
            $result += [
                'tax_number' => $this->text($financial),
                'email' => $this->text($contact, 'ElectronicMail'),
                'phone' => $this->text($contact, 'Telephone'),
                'iban' => '',
                'bic' => '',
                'account_name' => '',
            ];
            // Populated by caller's document through account details is not part of Party.
        } else {
            $result['customer_number'] = $this->text($party, 'EndpointID');
        }
        return $result;
    }

    private function parseSkonto(string $text, string $issueDate): array
    {
        $result = ['percent' => 0.0, 'days' => 0, 'due_date' => ''];
        if (preg_match('/#SKONTO#TAGE\s*=\s*(\d+)#PROZENT\s*=\s*(\d+(?:[.,]\d+)?)#/iu', $text, $match)) {
            $result['days'] = (int)$match[1];
            $result['percent'] = $this->number(str_replace(',', '.', $match[2]));
            if ($issueDate !== '') {
                try {
                    $date = new \DateTimeImmutable($issueDate);
                    $result['due_date'] = $date->modify('+' . $result['days'] . ' days')->format('Y-m-d');
                } catch (\Throwable $e) {
                    // Invalid source dates remain empty.
                }
            }
        }
        return $result;
    }

    private function decodePdfStream(string $dictionary, string $stream): ?string
    {
        $stream = preg_replace('/(?:\r\n|\n|\r)$/', '', $stream) ?? $stream;
        if (stripos($dictionary, '/FlateDecode') !== false) {
            // Enforce strict upper bound (+1 byte sentinel) to prevent decompression bomb OOM Fatal Errors
            $limit = self::MAX_DECOMPRESSED_BYTES + 1;
            $decoded = @gzuncompress($stream, $limit);
            if ($decoded === false) {
                $decoded = @gzinflate($stream, $limit);
            }
            if ($decoded === false) {
                $decoded = @gzdecode($stream, $limit);
            }
            if ($decoded === false || strlen($decoded) > self::MAX_DECOMPRESSED_BYTES) {
                return null;
            }
            return $decoded;
        }
        if (preg_match('/\/Filter\s*(?:\[|\s*\/)/', $dictionary)) {
            return null;
        }
        if (strlen($stream) > self::MAX_DECOMPRESSED_BYTES) {
            return null;
        }
        return $stream;
    }

    /**
     * Read indirect objects, then expand any object streams into the same object-number map.
     *
     * @return array<int, array{dictionary:string,stream:?string}>
     */
    private function pdfObjects(string $pdf): array
    {
        $objects = [];
        if (preg_match_all('/(?:^|[\r\n])\s*(\d+)\s+(\d+)\s+obj\b(.*?)\bendobj\b/s', $pdf, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $body = $match[3];
                $stream = null;
                $dictionary = $body;
                if (preg_match('/\bstream(?:\r\n|\n|\r)/', $body, $streamStart, PREG_OFFSET_CAPTURE)) {
                    $offset = $streamStart[0][1] + strlen($streamStart[0][0]);
                    $dictionary = substr($body, 0, $streamStart[0][1]);
                    $stream = substr($body, $offset);
                    if (preg_match('/\/Length\s+(\d+)(?!\s+\d+\s+R)\b/', $dictionary, $streamLength) === 1
                        && (int)$streamLength[1] <= strlen($stream)) {
                        $stream = substr($stream, 0, (int)$streamLength[1]);
                    } else {
                        $stream = preg_replace('/(?:\r\n|\n|\r)?endstream\s*$/', '', $stream) ?? $stream;
                    }
                }
                $objects[(int)$match[1]] = ['dictionary' => $dictionary, 'stream' => $stream];
            }
        }

        foreach ($objects as $object) {
            if ($object['stream'] === null || preg_match('/\/Type\s*\/ObjStm\b/i', $object['dictionary']) !== 1) {
                continue;
            }
            $decoded = $this->decodePdfStream($object['dictionary'], $object['stream']);
            if ($decoded === null
                || preg_match('/\/N\s+(\d+)\b/', $object['dictionary'], $countMatch) !== 1
                || preg_match('/\/First\s+(\d+)\b/', $object['dictionary'], $firstMatch) !== 1) {
                continue;
            }
            $count = (int)$countMatch[1];
            $first = (int)$firstMatch[1];
            if ($count < 1 || $first < 0 || $first > strlen($decoded)) {
                continue;
            }
            $header = substr($decoded, 0, $first);
            if (preg_match_all('/(\d+)\s+(\d+)/', $header, $pairs, PREG_SET_ORDER) !== $count) {
                continue;
            }
            for ($i = 0; $i < $count; $i++) {
                $number = (int)$pairs[$i][1];
                $start = $first + (int)$pairs[$i][2];
                $end = $i + 1 < $count ? $first + (int)$pairs[$i + 1][2] : strlen($decoded);
                if ($start < $first || $end < $start || $end > strlen($decoded)) {
                    continue;
                }
                $objects[$number] = ['dictionary' => substr($decoded, $start, $end - $start), 'stream' => null];
            }
        }
        return $objects;
    }

    /**
     * Return a raw PDF value for a dictionary key, preserving nested dictionaries/strings.
     */
    private function pdfDictionaryValue(string $dictionary, string $key): ?string
    {
        if (preg_match('/(?<![A-Za-z0-9])\/' . preg_quote($key, '/') . '\b\s*/', $dictionary, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $start = $match[0][1] + strlen($match[0][0]);
        $length = strlen($dictionary);
        if ($start >= $length) {
            return null;
        }
        if (substr($dictionary, $start, 2) === '<<') {
            $depth = 0;
            for ($i = $start; $i < $length - 1; $i++) {
                $pair = substr($dictionary, $i, 2);
                if ($pair === '<<') {
                    $depth++;
                    $i++;
                } elseif ($pair === '>>') {
                    $depth--;
                    $i++;
                    if ($depth === 0) {
                        return substr($dictionary, $start, $i - $start + 1);
                    }
                }
            }
            return null;
        }
        $first = $dictionary[$start];
        if ($first === '(') {
            $depth = 1;
            $escaped = false;
            for ($i = $start + 1; $i < $length; $i++) {
                $char = $dictionary[$i];
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '(') {
                    $depth++;
                } elseif ($char === ')' && --$depth === 0) {
                    return substr($dictionary, $start, $i - $start + 1);
                }
            }
            return null;
        }
        if ($first === '<') {
            $end = strpos($dictionary, '>', $start + 1);
            return $end === false ? null : substr($dictionary, $start, $end - $start + 1);
        }
        if (preg_match('/^\d+\s+\d+\s+R\b/', substr($dictionary, $start), $reference) === 1) {
            return $reference[0];
        }
        if (preg_match('/^[^\s<>\[\]()]+/', substr($dictionary, $start), $token) === 1) {
            return $token[0];
        }
        return null;
    }

    private function decodePdfString(string $token): string
    {
        $token = trim($token);
        if ($token === '') {
            return '';
        }
        if ($token[0] === '(' && str_ends_with($token, ')')) {
            $value = $this->pdfUnescape(substr($token, 1, -1));
        } elseif ($token[0] === '<' && str_ends_with($token, '>') && !str_starts_with($token, '<<')) {
            $hex = preg_replace('/\s+/', '', substr($token, 1, -1)) ?? '';
            if ((strlen($hex) % 2) !== 0) {
                $hex .= '0';
            }
            $value = @hex2bin($hex);
            if (!is_string($value)) {
                return '';
            }
        } else {
            return '';
        }
        if (str_starts_with($value, "\xFE\xFF")) {
            return $this->utf16BeToUtf8(substr($value, 2));
        }
        return $value;
    }

    private function utf16BeToUtf8(string $value): string
    {
        $result = '';
        $length = strlen($value);
        for ($i = 0; $i + 1 < $length; $i += 2) {
            $codepoint = (ord($value[$i]) << 8) | ord($value[$i + 1]);
            if ($codepoint >= 0xD800 && $codepoint <= 0xDBFF && $i + 3 < $length) {
                $low = (ord($value[$i + 2]) << 8) | ord($value[$i + 3]);
                if ($low >= 0xDC00 && $low <= 0xDFFF) {
                    $codepoint = 0x10000 + (($codepoint - 0xD800) << 10) + ($low - 0xDC00);
                    $i += 2;
                }
            }
            if ($codepoint <= 0x7F) {
                $result .= chr($codepoint);
            } elseif ($codepoint <= 0x7FF) {
                $result .= chr(0xC0 | ($codepoint >> 6)) . chr(0x80 | ($codepoint & 0x3F));
            } elseif ($codepoint <= 0xFFFF) {
                $result .= chr(0xE0 | ($codepoint >> 12)) . chr(0x80 | (($codepoint >> 6) & 0x3F)) . chr(0x80 | ($codepoint & 0x3F));
            } else {
                $result .= chr(0xF0 | ($codepoint >> 18)) . chr(0x80 | (($codepoint >> 12) & 0x3F))
                    . chr(0x80 | (($codepoint >> 6) & 0x3F)) . chr(0x80 | ($codepoint & 0x3F));
            }
        }
        return $result;
    }

    private function looksLikeXml(string $value): bool
    {
        return preg_match('/^\s*(?:<\?xml\b|<[A-Za-z_][\w:.-]*(?:\s|>))/s', $value) === 1;
    }

    private function pdfUnescape(string $value): string
    {
        return preg_replace_callback('/\\\\([0-7]{1,3}|.)/s', static function (array $m): string {
            if (preg_match('/^[0-7]{1,3}$/', $m[1])) {
                return chr(octdec($m[1]) & 0xff);
            }
            return match ($m[1]) {
                'n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\b", 'f' => "\f",
                default => $m[1],
            };
        }, $value) ?? $value;
    }

    private function child(?DOMNode $node, string $name): ?DOMNode
    {
        if ($node === null) {
            return null;
        }
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && ($name === '' || $child->localName === $name)) {
                return $child;
            }
        }
        return null;
    }

    /** @return DOMElement[] */
    private function children(?DOMNode $node, string $name): array
    {
        $result = [];
        if ($node === null) {
            return $result;
        }
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $name) {
                $result[] = $child;
            }
        }
        return $result;
    }

    private function text(?DOMNode $node, string $childName = ''): string
    {
        if ($childName !== '') {
            $node = $this->child($node, $childName);
        }
        return $node === null ? '' : trim($node->textContent);
    }

    private function texts(?DOMNode $node, string $name): array
    {
        $result = [];
        foreach ($this->children($node, $name) as $child) {
            $value = trim($child->textContent);
            if ($value !== '') {
                $result[] = $value;
            }
        }
        return $result;
    }

    private function attribute(?DOMNode $node, string $name): string
    {
        return $node instanceof DOMElement ? trim($node->getAttribute($name)) : '';
    }

    private function number(string $value): float
    {
        if ($value === '') {
            return 0.0;
        }
        return is_numeric($value) ? (float)$value : 0.0;
    }

    private function nullableNumber(string $value): ?float
    {
        $value = trim($value);
        return $value !== '' && is_numeric($value) ? (float)$value : null;
    }

    private function date(string $value, string $format = ''): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if ($format === '102' || preg_match('/^\d{8}$/', $value)) {
            $parsed = \DateTimeImmutable::createFromFormat('!Ymd', $value);
            return $parsed !== false && $parsed->format('Ymd') === $value ? $parsed->format('Y-m-d') : '';
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10));
        return $parsed !== false && $parsed->format('Y-m-d') === substr($value, 0, 10)
            ? $parsed->format('Y-m-d')
            : '';
    }
}
