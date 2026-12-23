<?php

require_once __DIR__ . '/../../classes/Components/EInvoice/EInvoiceParserService.php';
require_once __DIR__ . '/../../classes/Components/EInvoice/EInvoiceHtmlRenderer.php';

use Xentral\Components\EInvoice\EInvoiceHtmlRenderer;
use Xentral\Components\EInvoice\EInvoiceParserService;

/**
 * Standalone CLI regression tests for e-invoice parsing and preview output.
 */
class EInvoiceParserTest
{
    private EInvoiceParserService $parser;
    private int $passed = 0;
    private int $failed = 0;

    public function __construct()
    {
        $this->parser = new EInvoiceParserService();
    }

    public function run(): void
    {
        $this->testUblInvoiceAndSkonto();
        $this->testUblCreditNote();
        $this->testCii();
        $this->testNullableTotalsAndMissingFields();
        $this->testHybridPdf();
        $this->testHybridPdfWithIndirectLength();
        $this->testPdfObjectStreamFilespec();
        $this->testSecurityAndInvalidInputs();
        $this->testRendererEscaping();

        echo "\nTests abgeschlossen: {$this->passed} bestanden, {$this->failed} fehlgeschlagen.\n";
        if ($this->failed > 0) {
            exit(1);
        }
    }

    private function testUblInvoiceAndSkonto(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2">
  <CustomizationID>XRechnung</CustomizationID><ProfileID>EN16931</ProfileID>
  <ID>INV-42</ID><IssueDate>2026-01-20</IssueDate><InvoiceTypeCode>380</InvoiceTypeCode>
  <DocumentCurrencyCode>EUR</DocumentCurrencyCode><BuyerReference>BR-1</BuyerReference>
  <OrderReference><ID>PO-7</ID></OrderReference>
  <Note>Interne Notiz</Note>
  <AccountingSupplierParty><Party><PartyName><Name>Seller GmbH</Name></PartyName>
    <PostalAddress><StreetName>Hauptstr. 1</StreetName><CityName>Berlin</CityName><PostalZone>10115</PostalZone><Country><IdentificationCode>DE</IdentificationCode></Country></PostalAddress>
    <PartyTaxScheme><CompanyID>DE123456789</CompanyID></PartyTaxScheme>
    <PartyLegalEntity><CompanyID>12/345/67890</CompanyID></PartyLegalEntity>
    <Contact><ElectronicMail>seller@example.test</ElectronicMail></Contact>
  </Party></AccountingSupplierParty>
  <AccountingCustomerParty><Party><PartyName><Name>Buyer AG</Name></PartyName><EndpointID schemeID="0204">C-1</EndpointID></Party></AccountingCustomerParty>
  <PaymentMeans><PayeeFinancialAccount><ID>DE89370400440532013000</ID><Name>Seller GmbH</Name><FinancialInstitutionBranch><ID>COBADEFFXXX</ID></FinancialInstitutionBranch></PayeeFinancialAccount></PaymentMeans>
  <PaymentTerms><Note>#SKONTO#TAGE=10#PROZENT=2.00#</Note></PaymentTerms>
  <TaxTotal><TaxAmount>19.00</TaxAmount><TaxSubtotal><TaxableAmount>100</TaxableAmount><TaxAmount>19</TaxAmount><TaxCategory><ID>S</ID><Percent>19</Percent></TaxCategory></TaxSubtotal></TaxTotal>
  <LegalMonetaryTotal><LineExtensionAmount>100</LineExtensionAmount><TaxExclusiveAmount>100</TaxExclusiveAmount><TaxInclusiveAmount>119</TaxInclusiveAmount><PayableAmount>119</PayableAmount></LegalMonetaryTotal>
  <InvoiceLine><ID>1</ID><InvoicedQuantity unitCode="C62">2</InvoicedQuantity><LineExtensionAmount>100</LineExtensionAmount><Item><Name>Testartikel</Name><ClassifiedTaxCategory><ID>S</ID><Percent>19</Percent></ClassifiedTaxCategory></Item><Price><PriceAmount>50</PriceAmount></Price></InvoiceLine>
</Invoice>
XML;
        $parsed = $this->parser->parseContent($xml, 'xrechnung.xml');
        $this->assert(is_array($parsed), 'UBL 2.1 Invoice wird erkannt');
        if ($parsed === null) {
            return;
        }
        $this->assertSame('ubl_invoice', $parsed['format'], 'UBL Invoice Format');
        $this->assertSame('INV-42', $parsed['document']['invoice_number'], 'UBL Rechnungsnummer');
        $this->assertSame('2026-01-30', $parsed['skonto']['due_date'], 'Skonto-Frist wird berechnet');
        $this->assertSame('2026-01-30', $parsed['document']['due_date'], 'Skonto-Fälligkeit wird als Fälligkeitsdatum übernommen');
        $this->assertSame(2.0, $parsed['skonto']['percent'], 'Skonto-Prozentsatz');
        $this->assertSame('DE89370400440532013000', $parsed['seller']['iban'], 'UBL IBAN');
        $this->assertSame(1, count($parsed['lines']), 'UBL Position vorhanden');
    }

    private function testUblCreditNote(): void
    {
        $xml = '<CreditNote xmlns="urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2"><ID>CN-9</ID><IssueDate>2025-03-04</IssueDate><CreditNoteTypeCode>381</CreditNoteTypeCode><DocumentCurrencyCode>EUR</DocumentCurrencyCode><LegalMonetaryTotal><PayableAmount>10</PayableAmount></LegalMonetaryTotal></CreditNote>';
        $parsed = $this->parser->parseContent($xml);
        $this->assert(is_array($parsed), 'UBL 2.1 CreditNote wird erkannt');
        $this->assertSame('ubl_creditnote', $parsed['format'] ?? '', 'CreditNote-Format');
        $this->assertSame('CN-9', $parsed['document']['invoice_number'] ?? '', 'CreditNote-Nummer');
    }

    private function testCii(): void
    {
        $xml = $this->validCiiInvoice();
        $parsed = $this->parser->parseContent($xml, 'factur-x.xml');
        $this->assert(is_array($parsed), 'CII CrossIndustryInvoice wird erkannt');
        if ($parsed === null) {
            return;
        }
        $this->assertSame('cii', $parsed['format'], 'CII Format');
        $this->assertSame('2026-04-03', $parsed['document']['issue_date'], 'CII Datum 102 wird konvertiert');
        $this->assertSame(7.6, $parsed['totals']['tax_total_amount'], 'CII Steuerbetrag');
        $this->assertSame(19.0, $parsed['tax_breakdown'][0]['rate'], 'CII Steuersatz');
        $this->assertSame(1, count($parsed['lines']), 'CII Position');
        $this->assertSame(40.0, $parsed['lines'][0]['line_net_amount'], 'CII Positionsnettobetrag');
        $this->assertSame('DE123456789', $parsed['seller']['vat_id'], 'CII Seller VAT-ID mit schemeID VA');
        $this->assertSame('123/456/78901', $parsed['seller']['tax_number'], 'CII Seller Steuernummer mit schemeID FC');
    }

    private function testNullableTotalsAndMissingFields(): void
    {
        $zeroXml = '<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"><ID>ZERO-1</ID><IssueDate>2026-01-01</IssueDate><DocumentCurrencyCode>EUR</DocumentCurrencyCode><LegalMonetaryTotal><PayableAmount>0.00</PayableAmount></LegalMonetaryTotal></Invoice>';
        $zero = $this->parser->parseContent($zeroXml);
        $this->assertSame(0.0, $zero['totals']['payable_amount'] ?? null, 'Expliziter Zahlbetrag 0.00 bleibt 0.0');
        $this->assert(!in_array('payable_amount', $zero['missing_fields'] ?? [], true), 'Expliziter Zahlbetrag 0.00 gilt nicht als fehlend');

        $incompleteXml = <<<'XML'
<rsm:CrossIndustryInvoice xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100"
 xmlns:ram="urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100">
 <rsm:ExchangedDocument><ram:ID>INCOMPLETE-1</ram:ID></rsm:ExchangedDocument>
 <rsm:SupplyChainTradeTransaction><ram:ApplicableHeaderTradeSettlement>
  <ram:SpecifiedTradeSettlementHeaderMonetarySummation/>
 </ram:ApplicableHeaderTradeSettlement></rsm:SupplyChainTradeTransaction>
</rsm:CrossIndustryInvoice>
XML;
        $incomplete = $this->parser->parseContent($incompleteXml);
        $this->assertSame(null, $incomplete['totals']['payable_amount'] ?? null, 'Fehlender CII Zahlbetrag bleibt null');
        $this->assertSame(null, $incomplete['totals']['tax_inclusive_amount'] ?? null, 'Fehlender CII Bruttobetrag bleibt null');
        $this->assertSame('', $incomplete['document']['issue_date'] ?? null, 'Fehlendes Ausstellungsdatum bleibt leer');
        $this->assert(in_array('payable_amount', $incomplete['missing_fields'] ?? [], true), 'Fehlender Zahlbetrag wird ausgewiesen');
        $this->assert(in_array('issue_date', $incomplete['missing_fields'] ?? [], true), 'Fehlendes Ausstellungsdatum wird ausgewiesen');
    }

    private function testHybridPdf(): void
    {
        $xml = $this->validCiiInvoice();
        foreach ([true, false] as $decoyFirst) {
            $pdf = $this->hybridPdf($xml, $decoyFirst);
            $extracted = $this->parser->extractXmlFromPdf($pdf);
            $label = $decoyFirst ? 'Decoy vor Rechnung' : 'Rechnung vor Decoy';
            $this->assert(is_array($extracted), "Hybrid-PDF XML-Stream wird extrahiert ({$label})");
            $this->assertSame('factur-x.xml', $extracted['filename'] ?? '', "Factur-X-Dateiname exakt aufgelöst ({$label})");
            $parsed = $this->parser->parseContent($pdf, 'source.pdf');
            $this->assert(is_array($parsed), "Hybrid-PDF mit Factur-X und Decoy wird geparst ({$label})");
            if ($parsed !== null) {
                $this->assertSame('zugferd_pdf', $parsed['format'], "Hybrid-PDF Format ({$label})");
                $this->assertSame('CII-88', $parsed['document']['invoice_number'], "PDF-Rechnungsnummer ({$label})");
                $this->assertSame(hash('sha256', $pdf), $parsed['sha256'], "PDF-Prüfsumme bezieht sich auf Original ({$label})");
                $this->assertSame('factur-x.xml', $parsed['xml_filename'], "PDF-XML-Dateiname ({$label})");
            }
        }
    }

    private function validCiiInvoice(): string
    {
        return <<<'XML'
<?xml version="1.0"?>
<rsm:CrossIndustryInvoice xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100"
 xmlns:ram="urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100"
 xmlns:udt="urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100">
 <rsm:ExchangedDocumentContext><ram:GuidelineSpecifiedDocumentContextParameter><ram:ID>urn:cen.eu:en16931:2017</ram:ID></ram:GuidelineSpecifiedDocumentContextParameter></rsm:ExchangedDocumentContext>
 <rsm:ExchangedDocument><ram:ID>CII-88</ram:ID><ram:TypeCode>380</ram:TypeCode><ram:IssueDateTime><udt:DateTimeString format="102">20260403</udt:DateTimeString></ram:IssueDateTime></rsm:ExchangedDocument>
 <rsm:SupplyChainTradeTransaction>
  <ram:IncludedSupplyChainTradeLineItem><ram:AssociatedDocumentLineDocument><ram:LineID>1</ram:LineID></ram:AssociatedDocumentLineDocument><ram:SpecifiedTradeProduct><ram:Name>Leistung</ram:Name></ram:SpecifiedTradeProduct><ram:SpecifiedLineTradeAgreement><ram:NetPriceProductTradePrice><ram:ChargeAmount>20.00</ram:ChargeAmount></ram:NetPriceProductTradePrice></ram:SpecifiedLineTradeAgreement><ram:SpecifiedLineTradeDelivery><ram:BilledQuantity unitCode="HUR">2</ram:BilledQuantity></ram:SpecifiedLineTradeDelivery><ram:SpecifiedLineTradeSettlement><ram:ApplicableTradeTax><ram:CategoryCode>S</ram:CategoryCode><ram:RateApplicablePercent>19</ram:RateApplicablePercent></ram:ApplicableTradeTax><ram:SpecifiedTradeSettlementLineMonetarySummation><ram:LineTotalAmount>40</ram:LineTotalAmount></ram:SpecifiedTradeSettlementLineMonetarySummation></ram:SpecifiedLineTradeSettlement></ram:IncludedSupplyChainTradeLineItem>
  <ram:ApplicableHeaderTradeAgreement><ram:SellerTradeParty><ram:Name>Lieferant</ram:Name><ram:SpecifiedTaxRegistration><ram:ID schemeID="VA">DE123456789</ram:ID></ram:SpecifiedTaxRegistration><ram:SpecifiedTaxRegistration><ram:ID schemeID="FC">123/456/78901</ram:ID></ram:SpecifiedTaxRegistration><ram:PostalTradeAddress><ram:PostcodeCode>20095</ram:PostcodeCode><ram:LineOne>Str. 2</ram:LineOne><ram:CityName>Hamburg</ram:CityName><ram:CountryID>DE</ram:CountryID></ram:PostalTradeAddress></ram:SellerTradeParty><ram:BuyerTradeParty><ram:Name>Kunde</ram:Name></ram:BuyerTradeParty></ram:ApplicableHeaderTradeAgreement>
  <ram:ApplicableHeaderTradeDelivery/>
  <ram:ApplicableHeaderTradeSettlement><ram:InvoiceCurrencyCode>EUR</ram:InvoiceCurrencyCode><ram:ApplicableTradeTax><ram:CalculatedAmount>7.60</ram:CalculatedAmount><ram:TypeCode>VAT</ram:TypeCode><ram:BasisAmount>40</ram:BasisAmount><ram:CategoryCode>S</ram:CategoryCode><ram:RateApplicablePercent>19</ram:RateApplicablePercent></ram:ApplicableTradeTax><ram:SpecifiedTradeSettlementHeaderMonetarySummation><ram:LineTotalAmount>40</ram:LineTotalAmount><ram:TaxBasisTotalAmount>40</ram:TaxBasisTotalAmount><ram:TaxTotalAmount>7.60</ram:TaxTotalAmount><ram:GrandTotalAmount>47.60</ram:GrandTotalAmount><ram:DuePayableAmount>47.60</ram:DuePayableAmount></ram:SpecifiedTradeSettlementHeaderMonetarySummation></ram:ApplicableHeaderTradeSettlement>
 </rsm:SupplyChainTradeTransaction>
</rsm:CrossIndustryInvoice>
XML;
    }

    private function hybridPdf(string $invoiceXml, bool $decoyFirst): string
    {
        $decoy = gzcompress('<attachment><message>not an invoice</message></attachment>');
        $invoice = gzcompress($invoiceXml);
        $objects = [
            "1 0 obj\n<< /Type /Catalog /Names << /EmbeddedFiles 2 0 R >> >>\nendobj\n",
            "2 0 obj\n<< /Names [(attachment.xml) 3 0 R (factur-x.xml) 5 0 R] >>\nendobj\n",
            "3 0 obj\n<< /Type /Filespec /F (attachment.xml) /EF << /F 4 0 R >> >>\nendobj\n",
            "4 0 obj\n<< /Type /EmbeddedFile /Subtype /text#2Fxml /Filter [/FlateDecode] /Length " . strlen($decoy) . " >>\nstream\n" . $decoy . "\nendstream\nendobj\n",
            "5 0 obj\n<< /Type /Filespec /F (factur-x.xml) /EF << /F 6 0 R >> >>\nendobj\n",
            "6 0 obj\n<< /Type /EmbeddedFile /Subtype /text#2Fxml /Filter /FlateDecode /Length " . strlen($invoice) . " >>\nstream\n" . $invoice . "\nendstream\nendobj\n",
        ];
        $order = $decoyFirst ? [0, 1, 2, 3, 4, 5] : [0, 1, 4, 5, 2, 3];
        $pdf = "%PDF-1.7\n";
        foreach ($order as $index) {
            $pdf .= $objects[$index];
        }
        return $pdf . "%%EOF";
    }

    private function testPdfObjectStreamFilespec(): void
    {
        $xml = $this->validCiiInvoice();
        $compressedXml = gzcompress($xml);
        $packedObject = '<< /Type /Filespec /F (factur-x.xml) /EF << /F 4 0 R >> >>';
        $header = '3 0 ';
        $objectStream = gzcompress($header . $packedObject);
        $pdf = "%PDF-1.7\n"
            . "1 0 obj\n<< /Type /Catalog >>\nendobj\n"
            . "4 0 obj\n<< /Type /EmbeddedFile /Filter /FlateDecode /Length " . strlen($compressedXml) . " >>\nstream\n"
            . $compressedXml . "\nendstream\nendobj\n"
            . "7 0 obj\n<< /Type /ObjStm /N 1 /First " . strlen($header) . " /Filter /FlateDecode /Length " . strlen($objectStream) . " >>\nstream\n"
            . $objectStream . "\nendstream\nendobj\n%%EOF";
        $extracted = $this->parser->extractXmlFromPdf($pdf);
        $this->assertSame('factur-x.xml', $extracted['filename'] ?? '', 'Filespec aus PDF-Objektstream wird mit Objekt-ID aufgelöst');
        $this->assertSame($xml, $extracted['xml'] ?? '', 'PDF-Objektstream verweist auf richtigen XML-Stream');
    }

    private function testSecurityAndInvalidInputs(): void
    {
        $xxe = '<!DOCTYPE Invoice [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"><ID>&xxe;</ID></Invoice>';
        $this->assertSame(null, $this->parser->parseContent($xxe), 'DOCTYPE/XXE wird abgelehnt');

        // UTF-16 encoded DOCTYPE/ENTITY must also be rejected via $dom->doctype check (P2-1)
        $utf16Xxe = "\xFF\xFE" . mb_convert_encoding(
            '<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE Invoice [<!ENTITY x "INTERNAL">]><Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"><ID>&x;</ID></Invoice>',
            'UTF-16LE',
            'UTF-8'
        );
        $this->assertSame(null, $this->parser->parseContent($utf16Xxe), 'UTF-16 DOCTYPE/XXE wird abgelehnt');

        // Decompression bomb (>20 MiB decompressed from tiny FlateDecode stream) must return null without OOM (P1-1)
        $hugePayload = str_repeat('A', 25 * 1024 * 1024);
        $compressedBomb = gzcompress($hugePayload, 9);
        unset($hugePayload);
        $bombPdf = "%PDF-1.7\n1 0 obj\n<< /Type /EmbeddedFile /Subtype /text#2Fxml /Filter /FlateDecode /Length "
            . strlen($compressedBomb) . " >>\nstream\n" . $compressedBomb . "\nendstream\nendobj\n%%EOF";
        $this->assertSame(null, $this->parser->parseContent($bombPdf, 'bomb.pdf'), 'PDF Decompression-Bomb (>20 MiB) wird ohne OOM abgelehnt');

        $this->assertSame(null, $this->parser->parseContent('kein XML'), 'Plaintext wird abgelehnt');
        $this->assertSame(null, $this->parser->parseContent("%PDF-1.4\n%%EOF"), 'PDF ohne eingebettetes XML wird abgelehnt');
        $this->assertSame(null, $this->parser->parseFile('/path/that/does/not/exist'), 'Ungültiger Dateipfad wird abgelehnt');
    }

    private function testHybridPdfWithIndirectLength(): void
    {
        $cii = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rsm:CrossIndustryInvoice xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100"
  xmlns:ram="urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100"
  xmlns:udt="urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100">
  <rsm:ExchangedDocument><ram:ID>FX-INDIRECT-LEN-2026</ram:ID><ram:TypeCode>380</ram:TypeCode><ram:IssueDateTime><udt:DateTimeString format="102">20261120</udt:DateTimeString></ram:IssueDateTime></rsm:ExchangedDocument>
  <rsm:SupplyChainTradeTransaction>
    <ram:ApplicableHeaderTradeAgreement><ram:SellerTradeParty><ram:Name>Acrobat PDF GmbH</ram:Name><ram:SpecifiedTaxRegistration><ram:ID schemeID="VA">DE555666777</ram:ID></ram:SpecifiedTaxRegistration></ram:SellerTradeParty></ram:ApplicableHeaderTradeAgreement>
    <ram:ApplicableHeaderTradeSettlement><ram:InvoiceCurrencyCode>EUR</ram:InvoiceCurrencyCode><ram:SpecifiedTradeSettlementHeaderMonetarySummation><ram:GrandTotalAmount>119.00</ram:GrandTotalAmount><ram:DuePayableAmount>119.00</ram:DuePayableAmount></ram:SpecifiedTradeSettlementHeaderMonetarySummation></ram:ApplicableHeaderTradeSettlement>
  </rsm:SupplyChainTradeTransaction>
</rsm:CrossIndustryInvoice>
XML;
        $compressed = gzcompress($cii);
        $pdf = "%PDF-1.7\n"
            . "2 0 obj\n<< /Type /Filespec /F (factur-x.xml) /UF (factur-x.xml) /EF << /F 4 0 R >> >>\nendobj\n"
            . "3 0 obj\n" . strlen($compressed) . "\nendobj\n"
            . "4 0 obj\n<< /Type /EmbeddedFile /Filter /FlateDecode /Length 3 0 R >>\nstream\n" . $compressed . "\nendstream\nendobj\n%%EOF";

        $extracted = $this->parser->extractXmlFromPdf($pdf);
        $this->assert($extracted !== null, 'Hybrid-PDF mit indirektem /Length 3 0 R wird extrahiert');
        $parsed = $this->parser->parseContent($pdf, 'acrobat-factur-x.pdf');
        $this->assert($parsed !== null, 'Hybrid-PDF mit indirektem /Length 3 0 R wird geparst');
        $this->assertSame('FX-INDIRECT-LEN-2026', $parsed['document']['invoice_number'] ?? null, 'Indirektes /Length liefert vollständige Rechnungsnummer');
    }

    private function testRendererEscaping(): void
    {
        $renderer = new EInvoiceHtmlRenderer();
        $html = $renderer->renderHtml([
            'format' => 'ubl_invoice',
            'sha256' => 'abc123',
            'document' => ['invoice_number' => '<img src=x onerror=alert(1)>', 'currency' => 'EUR'],
            'seller' => ['name' => '<script>alert(1)</script>', 'iban' => 'DE123'],
            'buyer' => ['name' => 'Buyer'],
            'totals' => ['payable_amount' => 1],
            'lines' => [['name' => '<svg onload=alert(1)>', 'description' => '', 'unit_price' => 1]],
        ], ['download_url' => 'javascript:alert(1)']);
        $this->assert(!str_contains($html, '<script>alert(1)</script>'), 'Dynamische Inhalte werden escaped');
        $this->assert(str_contains($html, '&lt;script&gt;'), 'HTML-Inhalt ist escaped ausgegeben');
        $this->assert(!str_contains($html, 'href="javascript:'), 'Unsichere Download-URL wird verworfen');
        $this->assert(str_contains($html, '<!doctype html>'), 'HTML5-Ansicht wird erzeugt');
    }

    private function assert(bool $condition, string $message): void
    {
        if ($condition) {
            $this->passed++;
            echo "[PASS] {$message}\n";
        } else {
            $this->failed++;
            echo "[FAIL] {$message}\n";
        }
    }

    private function assertSame($expected, $actual, string $message): void
    {
        $this->assert($expected === $actual, $message . ($expected === $actual ? '' : ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')'));
    }
}

(new EInvoiceParserTest())->run();
