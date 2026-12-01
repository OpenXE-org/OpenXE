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

        $candidates = [];
        $names = [];
        if (preg_match_all('/\/(?:UF|F)\s*\(([^)]{1,512})\)/', $pdfContent, $nameMatches)) {
            foreach ($nameMatches[1] as $name) {
                $names[] = $this->pdfUnescape($name);
            }
        }
        if (preg_match_all('/\/(?:UF|F)\s*<([0-9A-Fa-f]{2,1024})>/', $pdfContent, $hexMatches)) {
            foreach ($hexMatches[1] as $name) {
                $decoded = @hex2bin($name);
                if (is_string($decoded)) {
                    $names[] = $this->pdfUnescape($decoded);
                }
            }
        }

        // Stream object extraction handles both normal objects and compressed streams.
        if (preg_match_all('/(\d+)\s+\d+\s+obj\b(.*?)\bstream(?:\r\n|\n|\r)(.*?)\bendstream/s', $pdfContent, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $dictionary = $match[2];
                $stream = $match[3];
                $decoded = $this->decodePdfStream($dictionary, $stream);
                if ($decoded === null) {
                    continue;
                }

                $isEmbedded = stripos($dictionary, '/EmbeddedFile') !== false
                    || preg_match('/\/Subtype\s*\/text#2Fxml\b/i', $dictionary)
                    || stripos($dictionary, '/XML') !== false
                    || $this->looksLikeXml($decoded);
                if (!$isEmbedded) {
                    continue;
                }

                $filename = $this->filenameForPdfObject($pdfContent, $match[1], $dictionary, $names);
                $candidates[] = ['xml' => $decoded, 'filename' => $filename];
            }
        }

        // Object streams can contain compressed file-spec dictionaries. Inflate them and
        // inspect the expanded representation for associated embedded-file references.
        if (preg_match_all('/(\d+)\s+\d+\s+obj\b(.*?)\bstream(?:\r\n|\n|\r)(.*?)\bendstream/s', $pdfContent, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                if (stripos($match[2], '/ObjStm') === false) {
                    continue;
                }
                $decoded = $this->decodePdfStream($match[2], $match[3]);
                if ($decoded !== null && preg_match_all('/\/(?:UF|F)\s*\(([^)]{1,512})\)/', $decoded, $found)) {
                    foreach ($found[1] as $name) {
                        $names[] = $this->pdfUnescape($name);
                    }
                }
            }
        }

        usort($candidates, static function (array $a, array $b): int {
            return self::filenameScore($b['filename']) <=> self::filenameScore($a['filename']);
        });
        foreach ($candidates as $candidate) {
            if ($this->parseXml($candidate['xml'], $candidate['filename'], '', null) !== null) {
                return $candidate;
            }
        }
        return null;
    }

    private static function filenameScore(string $filename): int
    {
        $lower = strtolower($filename);
        foreach (['factur-x.xml', 'zugferd-invoice.xml', 'xrechnung.xml', 'zugferd.xml'] as $priority => $known) {
            if (str_contains($lower, $known)) {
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
        ];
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
        $totals = [
            'line_extension_amount' => $this->number($this->text($legal, 'LineExtensionAmount')),
            'tax_exclusive_amount' => $this->number($this->text($legal, 'TaxExclusiveAmount')),
            'tax_total_amount' => $this->number($this->text($this->child($root, 'TaxTotal'), 'TaxAmount')),
            'tax_inclusive_amount' => $this->number($this->text($legal, 'TaxInclusiveAmount')),
            'prepaid_amount' => $this->number($this->text($legal, 'PrepaidAmount')),
            'payable_amount' => $this->number($this->text($legal, 'PayableAmount')),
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
        $taxTotal = 0.0;
        $breakdown = [];
        foreach ($this->children($settlement, 'ApplicableTradeTax') as $tax) {
            $taxAmount = $this->number($this->text($tax, 'CalculatedAmount'));
            $taxTotal += $taxAmount;
            $breakdown[] = [
                'category' => $this->text($tax, 'CategoryCode'),
                'rate' => $this->number($this->text($tax, 'RateApplicablePercent')),
                'taxable_amount' => $this->number($this->text($tax, 'BasisAmount')),
                'tax_amount' => $taxAmount,
                'exemption_reason' => $this->text($tax, 'ExemptionReason'),
            ];
        }
        $totalNode = $this->children($settlement, 'SpecifiedTradeSettlementHeaderMonetarySummation');
        if ($totalNode !== []) {
            foreach ($this->children($settlement, 'SpecifiedTradeSettlementHeaderMonetarySummation') as $node) {
                $taxTotal = $this->number($this->text($node, 'TaxTotalAmount')) ?: $taxTotal;
            }
        }
        $totals = [
            'line_extension_amount' => $this->number($this->text($monetary, 'LineTotalAmount')),
            'tax_exclusive_amount' => $this->number($this->text($monetary, 'TaxBasisTotalAmount')),
            'tax_total_amount' => $taxTotal,
            'tax_inclusive_amount' => $this->number($this->text($monetary, 'GrandTotalAmount')),
            'prepaid_amount' => $this->number($this->text($monetary, 'TotalPrepaidAmount')),
            'payable_amount' => $this->number($this->text($monetary, 'DuePayableAmount')),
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
        foreach ($this->children($party, 'SpecifiedTaxRegistration') as $registration) {
            $scheme = strtolower($this->attribute($this->child($registration, 'ID'), 'schemeID'));
            $value = $this->text($registration, 'ID');
            if (str_contains($scheme, 'vat') || str_contains($scheme, 'ust')) {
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
                'tax_number' => '',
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

    private function filenameForPdfObject(string $pdf, string $objectId, string $dictionary, array $names): string
    {
        foreach ($names as $name) {
            if (preg_match('/\.xml$/i', $name)) {
                return basename($name);
            }
        }
        if (preg_match('/\/(?:UF|F)\s*\(([^)]{1,512})\)/', $dictionary, $match)) {
            return basename($this->pdfUnescape($match[1]));
        }
        // Filename is commonly stored in the nearby Filespec object in the PDF.
        $pos = strpos($pdf, $objectId . ' 0 obj');
        $context = $pos === false ? '' : substr($pdf, max(0, $pos - 3000), 3000);
        if (preg_match('/\/(?:UF|F)\s*\(([^)]{1,512}\.xml)\)/i', $context, $match)) {
            return basename($this->pdfUnescape($match[1]));
        }
        foreach (['factur-x.xml', 'zugferd-invoice.xml', 'ZUGFeRD-invoice.xml', 'xrechnung.xml'] as $known) {
            if (stripos($pdf, $known) !== false) {
                return $known;
            }
        }
        return '';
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
