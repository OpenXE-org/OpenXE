<?php

require_once __DIR__ . '/../../classes/Components/Document/DocumentDataService.php';

use Xentral\Components\Document\DocumentDataService;

/**
 * Standalone Unit Tests for DocumentDataService EN 16931 Calculation Rules.
 */
class DocumentDataServiceTest
{
    private $service;
    private $passed = 0;
    private $failed = 0;

    public function __construct()
    {
        // Mock application core
        $app = new stdClass();
        $this->service = new DocumentDataService($app);
    }

    public function run()
    {
        echo "====================================================\n";
        echo "Running DocumentDataService EN 16931 Arithmetic Tests\n";
        echo "====================================================\n";

        $this->testSingleStandardTaxRate();
        $this->testMixedTaxRates();
        $this->testDiscountsAndRounding();
        $this->testTaxExemptDocument();
        $this->testPrestoredDbNetSums();
        $this->testZeroRatedItems();
        $this->testAlexForumDiscrepancyCase();
        $this->testUnitCodeMapping();
        $this->testDocumentRegistry();
        $this->testGutschriftCalculation();
        $this->testAuftragCalculation();
        $this->testAngebotWithOptionalAndExcludedPositions();
        $this->testBestellungCalculation();
        $this->testXRechnungTemplateRendering();
        $this->testElectronicInvoiceValidation();
        $this->testLineLevelAllowanceChargeDiscounts();
        $this->testHiddenPositionsAndOrphanedTaxGroups();
        $this->testWhitespaceTrimmingBuyerContactAndUnitCodes();
        $this->testRobustnessUnknownPaymentMethodOptionalPositionsAndNbspMandatory();
        $this->testPr331RoundingAndExcludedOnlyPositions();

        echo "----------------------------------------------------\n";
        echo "Tests completed: {$this->passed} passed, {$this->failed} failed.\n";
        echo "====================================================\n";

        if ($this->failed > 0) {
            exit(1);
        }
    }

    private function assert($condition, string $message)
    {
        if ($condition) {
            $this->passed++;
            echo "  [PASS] {$message}\n";
        } else {
            $this->failed++;
            echo "  [FAIL] {$message}\n";
        }
    }

    private function assertEquals($expected, $actual, string $message, float $delta = 0.0001)
    {
        $match = is_numeric($expected) && is_numeric($actual)
            ? abs(((float)$expected) - ((float)$actual)) <= $delta
            : $expected === $actual;

        if ($match) {
            $this->passed++;
            echo "  [PASS] {$message}\n";
        } else {
            $this->failed++;
            $expStr = var_export($expected, true);
            $actStr = var_export($actual, true);
            echo "  [FAIL] {$message} (Expected: {$expStr}, Actual: {$actStr})\n";
        }
    }

    /**
     * Scenario 1: Standard 19% invoice with multiple positions.
     */
    public function testSingleStandardTaxRate()
    {
        echo "\nTest 1: Standard 19% Invoice\n";

        $kopf = ['waehrung' => 'EUR', 'angezahlt' => 0];
        $positions = [
            ['id' => 1, 'menge' => 2, 'preis' => 10.00, 'rabatt' => 0, 'steuersatz' => 19.0],
            ['id' => 2, 'menge' => 3, 'preis' => 15.50, 'rabatt' => 0, 'steuersatz' => 19.0],
        ];

        $res = $this->service->calculateDocument('rechnung', $kopf, $positions);

        // BT-131: Line 1 = 20.00, Line 2 = 46.50
        $this->assertEquals(20.00, $res['positionen'][0]['umsatz_netto_gesamt'], 'BT-131 Line 1 net amount');
        $this->assertEquals(46.50, $res['positionen'][1]['umsatz_netto_gesamt'], 'BT-131 Line 2 net amount');

        // BT-106: Sum of lines = 66.50
        $this->assertEquals(66.50, $res['summen']['line_extension_amount'], 'BT-106 LineExtensionAmount');

        // BT-110: Tax 19% on 66.50 = 12.635 -> 12.64
        $this->assertEquals(12.64, $res['summen']['tax_total_amount'], 'BT-110 TaxTotalAmount');

        // BT-112: Tax inclusive = 66.50 + 12.64 = 79.14
        $this->assertEquals(79.14, $res['summen']['tax_inclusive_amount'], 'BT-112 TaxInclusiveAmount');

        // BT-115: Payable = 79.14
        $this->assertEquals(79.14, $res['summen']['payable_amount'], 'BT-115 PayableAmount');

        // Legacy Smarty template check: (umsatz_brutto_gesamt - steuer_gesamt) == LineExtensionAmount
        $legacyLineTotal = $res['summen']['tax_inclusive_amount'] - $res['summen']['tax_total_amount'];
        $this->assertEquals($res['summen']['line_extension_amount'], $legacyLineTotal, 'Smarty (brutto - steuer) == BT-106');

        // PDF summen_nach_steuersatz
        $this->assertEquals(12.64, $res['summen_nach_steuersatz']['19'], 'PDF summen_nach_steuersatz 19%');
    }

    /**
     * Scenario 2: Mixed rates (19% standard, 7% reduced).
     */
    public function testMixedTaxRates()
    {
        echo "\nTest 2: Mixed Tax Rates (19% and 7%)\n";

        $kopf = ['waehrung' => 'EUR', 'angezahlt' => 20.00];
        $positions = [
            ['id' => 1, 'menge' => 1, 'preis' => 100.00, 'rabatt' => 0, 'steuersatz' => 19.0],
            ['id' => 2, 'menge' => 2, 'preis' => 50.00, 'rabatt' => 0, 'steuersatz' => 7.0],
        ];

        $res = $this->service->calculateDocument('rechnung', $kopf, $positions);

        // BT-106: 100.00 + 100.00 = 200.00
        $this->assertEquals(200.00, $res['summen']['line_extension_amount'], 'BT-106 Net sum');

        // Tax breakdown: 19% on 100.00 = 19.00, 7% on 100.00 = 7.00
        $this->assertEquals(26.00, $res['summen']['tax_total_amount'], 'BT-110 Total tax');
        $this->assertEquals(226.00, $res['summen']['tax_inclusive_amount'], 'BT-112 Gross amount');

        // Prepayment 20.00: BT-115 = 206.00
        $this->assertEquals(206.00, $res['summen']['payable_amount'], 'BT-115 Payable after prepayment');

        $this->assertEquals(2, count($res['steuern']), 'Two VAT category groups');
        $this->assertEquals(19.00, $res['summen_nach_steuersatz']['19'], '19% tax breakdown');
        $this->assertEquals(7.00, $res['summen_nach_steuersatz']['7'], '7% tax breakdown');
    }

    /**
     * Scenario 3: Positions with line discount (rabatt) and 3-digit quantity.
     */
    public function testDiscountsAndRounding()
    {
        echo "\nTest 3: Discounts and Fractional Quantities\n";

        $kopf = ['waehrung' => 'EUR'];
        $positions = [
            // 3.5 hrs @ 85.00 EUR with 10% discount: 85 * 0.9 = 76.50 -> 3.5 * 76.50 = 267.75
            ['id' => 1, 'menge' => 3.5, 'preis' => 85.00, 'rabatt' => 10, 'steuersatz' => 19.0],
        ];

        $res = $this->service->calculateDocument('rechnung', $kopf, $positions);

        $this->assertEquals(267.75, $res['positionen'][0]['umsatz_netto_gesamt'], 'BT-131 Discounted net');
        $this->assertEquals(50.87, $res['summen']['tax_total_amount'], 'BT-110 19% of 267.75 = 50.8725 -> 50.87');
        $this->assertEquals(318.62, $res['summen']['tax_inclusive_amount'], 'BT-112 267.75 + 50.87 = 318.62');
    }

    /**
     * Scenario 4: Tax exempt document (ust_befreit).
     */
    public function testTaxExemptDocument()
    {
        echo "\nTest 4: Tax Exempt Document (ust_befreit)\n";

        $kopf = ['waehrung' => 'EUR', 'ust_befreit' => 1];
        $positions = [
            ['id' => 1, 'menge' => 1, 'preis' => 500.00, 'rabatt' => 0, 'steuersatz' => 19.0],
        ];

        $res = $this->service->calculateDocument('rechnung', $kopf, $positions);

        $this->assertEquals(500.00, $res['summen']['line_extension_amount'], 'BT-106 Net');
        $this->assertEquals(0.00, $res['summen']['tax_total_amount'], 'BT-110 Tax is 0');
        $this->assertEquals(500.00, $res['summen']['tax_inclusive_amount'], 'BT-112 Gross equals net');
        $this->assertEquals('E', $res['steuern'][0]['kategorie'], 'Category code is E (Exempt)');
    }

    /**
     * Scenario 5: Pre-stored DB umsatz_netto_gesamt preserves exact line sum.
     */
    public function testPrestoredDbNetSums()
    {
        echo "\nTest 5: Pre-stored DB Net Sums\n";

        $kopf = ['waehrung' => 'EUR'];
        $positions = [
            ['id' => 1, 'menge' => 1, 'preis' => 10.00, 'rabatt' => 0, 'steuersatz' => 19.0, 'umsatz_netto_gesamt' => '10.00'],
            ['id' => 2, 'menge' => 1, 'preis' => 20.00, 'rabatt' => 0, 'steuersatz' => 19.0, 'umsatz_netto_gesamt' => '20.00'],
        ];

        $res = $this->service->calculateDocument('rechnung', $kopf, $positions);

        $this->assertEquals(30.00, $res['summen']['line_extension_amount'], 'BT-106 matches DB sum');
    }

    /**
     * Scenario 6: Zero rated items (Z category).
     */
    public function testZeroRatedItems()
    {
        echo "\nTest 6: Zero Rated Items (Category Z)\n";

        $kopf = ['waehrung' => 'EUR', 'ust_befreit' => 0];
        $positions = [
            ['id' => 1, 'menge' => 1, 'preis' => 100.00, 'rabatt' => 0, 'steuersatz' => 0.0],
        ];

        $res = $this->service->calculateDocument('rechnung', $kopf, $positions);

        $this->assertEquals('Z', $res['steuern'][0]['kategorie'], 'Category code is Z for 0% non-exempt');
    }

    /**
     * Scenario 7: Real-world 1-cent discrepancy test case from Forum post 3407.
     *
     * In legacy OpenXE:
     * Line 1: 3 x 3.33 = 9.99 net -> 19% tax = 1.8981 -> rounded line tax = 1.90, gross = 11.89
     * Line 2: 3 x 3.33 = 9.99 net -> 19% tax = 1.8981 -> rounded line tax = 1.90, gross = 11.89
     * Line 3: 3 x 3.33 = 9.99 net -> 19% tax = 1.8981 -> rounded line tax = 1.90, gross = 11.89
     *
     * If summed line-by-line:
     * Net sum = 29.97.
     * Line tax sum = 1.90 + 1.90 + 1.90 = 5.70.
     * Gross sum = 35.67.
     *
     * BUT in EN 16931 / §14 UStG:
     * Tax must be calculated on aggregated net base:
     * 29.97 * 0.19 = 5.6943 -> 5.69!
     * Correct gross = 29.97 + 5.69 = 35.66.
     *
     * Notice the 1-cent difference between 5.70 and 5.69!
     * Schematron rejects 5.70 because 29.97 * 0.19 != 5.70.
     */
    public function testAlexForumDiscrepancyCase()
    {
        echo "\nTest 7: The Classic 1-Cent Discrepancy (Forum Post 3407)\n";

        $kopf = ['waehrung' => 'EUR'];
        $positions = [
            ['id' => 1, 'menge' => 3, 'preis' => 3.33, 'rabatt' => 0, 'steuersatz' => 19.0],
            ['id' => 2, 'menge' => 3, 'preis' => 3.33, 'rabatt' => 0, 'steuersatz' => 19.0],
            ['id' => 3, 'menge' => 3, 'preis' => 3.33, 'rabatt' => 0, 'steuersatz' => 19.0],
        ];

        $res = $this->service->calculateDocument('rechnung', $kopf, $positions);

        // BT-106 must be exactly 29.97
        $this->assertEquals(29.97, $res['summen']['line_extension_amount'], 'BT-106 Net base is 29.97');

        // Category tax must be round(29.97 * 0.19, 2) = 5.69 (NOT 5.70)
        $this->assertEquals(5.69, $res['summen']['tax_total_amount'], 'BT-110 Tax is 5.69 (EN 16931 category rule)');

        // BT-112 must be 29.97 + 5.69 = 35.66
        $this->assertEquals(35.66, $res['summen']['tax_inclusive_amount'], 'BT-112 Gross is 35.66');

        // In Smarty template: (brutto - tax) = 35.66 - 5.69 = 29.97 == BT-106!
        $smartyNet = round($res['umsatz_brutto_gesamt'] - $res['steuer_gesamt'], 2);
        $this->assertEquals(29.97, $smartyNet, 'Smarty template net formula gives exact 29.97 without rounding error');

        // PDF summen_nach_steuersatz gives 5.69
        $this->assertEquals(5.69, $res['summen_nach_steuersatz']['19'], 'PDF prints 5.69, perfectly matching XML');
    }

    /**
     * Scenario 8: Test UNECE Rec 20 Unit Code mapping.
     */
    public function testUnitCodeMapping()
    {
        echo "\nTest 8: UNECE Rec 20 Unit Code Mapping\n";

        $this->assertEquals('C62', $this->service->determineUnitCode('Stk'), 'Stk -> C62');
        $this->assertEquals('C62', $this->service->determineUnitCode('Stück'), 'Stück -> C62');
        $this->assertEquals('HUR', $this->service->determineUnitCode('Std'), 'Std -> HUR');
        $this->assertEquals('HUR', $this->service->determineUnitCode('Stunden'), 'Stunden -> HUR');
        $this->assertEquals('KGM', $this->service->determineUnitCode('kg'), 'kg -> KGM');
        $this->assertEquals('MTR', $this->service->determineUnitCode('m'), 'm -> MTR');
        $this->assertEquals('XPP', $this->service->determineUnitCode('pauschal'), 'pauschal -> XPP');
        $this->assertEquals('DAY', $this->service->determineUnitCode('Tage'), 'Tage -> DAY');
        $this->assertEquals('LTR', $this->service->determineUnitCode('Liter'), 'Liter -> LTR');
    }

    /**
     * Scenario 9: Test Document Registry and Alias resolution.
     */
    public function testDocumentRegistry()
    {
        echo "\nTest 9: Document Type Registry & Aliases\n";

        // Supported canonical types
        $expectedCanonical = ['rechnung', 'gutschrift', 'auftrag', 'angebot', 'bestellung', 'anfrage', 'preisanfrage', 'proformarechnung'];
        foreach ($expectedCanonical as $dt) {
            $this->assert(DocumentDataService::isSupportedDocType($dt), "DocType '{$dt}' is supported");
        }

        // Aliases
        $aliases = ['proforma', 'creditnote', 'invoice', 'order', 'offer', 'quote', 'purchaseorder'];
        foreach ($aliases as $alias) {
            $this->assert(DocumentDataService::isSupportedDocType($alias), "Alias '{$alias}' resolves to supported doc type");
        }

        // Unsupported types
        $this->assert(!DocumentDataService::isSupportedDocType('unknown_doc'), "Unknown doc type 'unknown_doc' is rejected");
        $this->assert(!DocumentDataService::isSupportedDocType('lieferschein'), "Lieferschein (no prices) is rejected");

        // getSupportedDocTypes list
        $supportedList = DocumentDataService::getSupportedDocTypes();
        $this->assertEquals(8, count($supportedList), 'Registry contains 8 canonical document types');
    }

    /**
     * Scenario 10: Test Credit Note (Gutschrift) Calculation.
     */
    public function testGutschriftCalculation()
    {
        echo "\nTest 10: Credit Note (Gutschrift) Calculation\n";

        $kopf = ['waehrung' => 'EUR', 'angezahlt' => 0];
        $positions = [
            ['id' => 10, 'menge' => 1, 'preis' => 120.00, 'rabatt' => 10, 'steuersatz' => 19.0], // Net: 108.00
            ['id' => 11, 'menge' => 2, 'preis' => 45.00, 'rabatt' => 0, 'steuersatz' => 19.0],  // Net: 90.00
        ];

        $res = $this->service->calculateDocument('gutschrift', $kopf, $positions);

        $this->assertEquals(108.00, $res['positionen'][0]['umsatz_netto_gesamt'], 'Gutschrift Line 1 discounted net');
        $this->assertEquals(90.00, $res['positionen'][1]['umsatz_netto_gesamt'], 'Gutschrift Line 2 net');
        $this->assertEquals(198.00, $res['summen']['line_extension_amount'], 'Gutschrift total net amount is 198.00');
        $this->assertEquals(37.62, $res['summen']['tax_total_amount'], 'Gutschrift tax (19% of 198.00) is 37.62');
        $this->assertEquals(235.62, $res['summen']['tax_inclusive_amount'], 'Gutschrift gross total is 235.62');
        $this->assertEquals(37.62, $res['summen_nach_steuersatz']['19'], 'Gutschrift summen_nach_steuersatz 19% matches');
    }

    /**
     * Scenario 11: Test Sales Order (Auftrag) Calculation.
     */
    public function testAuftragCalculation()
    {
        echo "\nTest 11: Sales Order (Auftrag) Calculation\n";

        $kopf = ['waehrung' => 'EUR', 'angezahlt' => 50.00];
        $positions = [
            ['id' => 20, 'menge' => 5, 'preis' => 20.00, 'rabatt' => 5, 'steuersatz' => 19.0],  // 5 * 19.00 = 95.00
            ['id' => 21, 'menge' => 10, 'preis' => 8.50, 'rabatt' => 0, 'steuersatz' => 7.0],   // 10 * 8.50 = 85.00
        ];

        $res = $this->service->calculateDocument('auftrag', $kopf, $positions);

        $this->assertEquals(95.00, $res['positionen'][0]['umsatz_netto_gesamt'], 'Auftrag Line 1 net');
        $this->assertEquals(85.00, $res['positionen'][1]['umsatz_netto_gesamt'], 'Auftrag Line 2 net');
        $this->assertEquals(180.00, $res['summen']['line_extension_amount'], 'Auftrag total net base is 180.00');
        // Tax: 19% of 95 = 18.05; 7% of 85 = 5.95; Total = 24.00
        $this->assertEquals(24.00, $res['summen']['tax_total_amount'], 'Auftrag tax total is 24.00');
        $this->assertEquals(204.00, $res['summen']['tax_inclusive_amount'], 'Auftrag gross total is 204.00');
        $this->assertEquals(154.00, $res['summen']['payable_amount'], 'Auftrag payable after 50.00 prepayment is 154.00');
    }

    /**
     * Scenario 12: Test Offer (Angebot) with Optional and Excluded Positions.
     */
    public function testAngebotWithOptionalAndExcludedPositions()
    {
        echo "\nTest 12: Offer (Angebot) with Optional & Excluded Positions\n";

        $kopf = ['waehrung' => 'EUR', 'angezahlt' => 0];
        $positions = [
            ['id' => 30, 'menge' => 1, 'preis' => 100.00, 'rabatt' => 0, 'steuersatz' => 19.0],
            ['id' => 31, 'menge' => 1, 'preis' => 50.00, 'rabatt' => 0, 'steuersatz' => 19.0, 'optional' => 1],
            ['id' => 32, 'menge' => 1, 'preis' => 25.00, 'rabatt' => 0, 'steuersatz' => 19.0, 'nicht_einrechnen' => 1],
        ];

        $res = $this->service->calculateDocument('angebot', $kopf, $positions);

        // Main document sums should ONLY include Line 30 (100.00)
        $this->assertEquals(100.00, $res['summen']['line_extension_amount'], 'Angebot main net sum excludes optional and nicht_einrechnen');
        $this->assertEquals(19.00, $res['summen']['tax_total_amount'], 'Angebot main tax sum is 19.00');
        $this->assertEquals(119.00, $res['summen']['tax_inclusive_amount'], 'Angebot main gross sum is 119.00');

        // Optional totals should capture Line 31 (50.00 net, 9.50 tax, 59.50 gross)
        $this->assertEquals(50.00, $res['summen']['optional_netto'], 'Angebot optional net sum is 50.00');
        $this->assertEquals(9.50, $res['summen']['optional_steuer'], 'Angebot optional tax sum is 9.50');
        $this->assertEquals(59.50, $res['summen']['optional'], 'Angebot optional gross total is 59.50');
    }

    /**
     * Scenario 13: Test Purchase Order (Bestellung) Calculation.
     */
    public function testBestellungCalculation()
    {
        echo "\nTest 13: Purchase Order (Bestellung) Calculation\n";

        $kopf = ['waehrung' => 'EUR', 'angezahlt' => 0];
        $positions = [
            ['id' => 40, 'menge' => 20, 'preis' => 4.50, 'rabatt' => 0, 'steuersatz' => 19.0],  // 90.00
            ['id' => 41, 'menge' => 10, 'preis' => 15.00, 'rabatt' => 0, 'steuersatz' => 19.0], // 150.00
        ];

        $res = $this->service->calculateDocument('bestellung', $kopf, $positions);

        $this->assertEquals(90.00, $res['positionen'][0]['umsatz_netto_gesamt'], 'Bestellung Line 1 net');
        $this->assertEquals(150.00, $res['positionen'][1]['umsatz_netto_gesamt'], 'Bestellung Line 2 net');
        $this->assertEquals(240.00, $res['summen']['line_extension_amount'], 'Bestellung total net is 240.00');
        $this->assertEquals(45.60, $res['summen']['tax_total_amount'], 'Bestellung tax (19% of 240.00) is 45.60');
        $this->assertEquals(285.60, $res['summen']['tax_inclusive_amount'], 'Bestellung gross total is 285.60');
    }

    /**
     * Scenario 14: Test dynamic XRechnung Smarty template rendering.
     */
    public function testXRechnungTemplateRendering()
    {
        echo "\nTest 14: Dynamic XRechnung UBL Template Rendering\n";

        require_once __DIR__ . '/../../vendor/smarty/smarty/libs/Smarty.class.php';

        $kopf = [
            'id' => 1,
            'belegnr' => '400001',
            'datum' => '2026-09-25',
            'waehrung' => 'EUR',
            'zahlungsweise' => [
                'name' => 'rechnung',
                'code' => '58',
                'konto' => [
                    'id' => 'DE89370400440532013000',
                    'name' => 'OpenXE Tech GmbH',
                    'institut' => 'BYLADEM1001',
                ],
                'text' => 'Rechnung zahlbar innerhalb von 14 Tagen.',
            ],
            'zahlungszieltage' => 14,
            'faelligkeitsdatum' => '2026-10-09',
            'leitwegid' => '04011000-12345-67',
            'ihrebestellnummer' => 'PO-9988',
            'bearbeiter' => 'Max Mustermann',
            'ansprechpartner' => 'Frau Erika Muster',
            'name' => 'Kunden AG',
            'strasse' => 'Kundenweg 2',
            'plz' => '10115',
            'ort' => 'Berlin',
            'land' => 'DE',
        ];

        $rechnungssteller = [
            'name' => 'OpenXE Tech GmbH',
            'strasse' => 'Hauptstr. 1',
            'plz' => '80331',
            'ort' => 'Muenchen',
            'land' => 'DE',
            'steuernummer' => '143/123/45678',
            'ustid' => 'DE987654321',
            'iban' => 'DE89370400440532013000',
            'bic' => 'BYLADEM1001',
            'emailadresseempfang' => 'rechnung@openxe-tech.de',
            'telefon' => '+49 89 1234567',
            'handelsregister' => 'HRB 123456',
            'amtsgericht' => 'Amtsgericht Muenchen',
        ];

        $adresse = [
            'name' => 'Kunden AG',
            'strasse' => 'Kundenweg 2',
            'plz' => '10115',
            'ort' => 'Berlin',
            'land' => 'DE',
            'kundennummer' => 'KD10020',
            'ustid' => 'DE112233445',
            'leitwegid' => '04011000-12345-67',
        ];

        $bearbeiter = [
            'name' => 'Mustermann',
            'vorname' => 'Max',
            'email' => 'm.mustermann@openxe-tech.de',
            'telefon' => '+49 89 1234567-88',
        ];

        $positions = [
            [
                'id' => 1,
                'menge' => 2,
                'preis' => 50.00,
                'rabatt' => 0,
                'steuersatz' => 19.0,
                'bezeichnung' => 'Entwicklung & Beratung',
                'beschreibung' => 'Architekturberatung E-Rechnung',
                'nummer' => 'ART-001',
                'einheit' => 'Std',
            ],
            [
                'id' => 2,
                'menge' => 1,
                'preis' => 25.00,
                'rabatt' => 0,
                'steuersatz' => 7.0,
                'bezeichnung' => 'Fachbuch E-Invoicing',
                'beschreibung' => 'Dokumentation',
                'nummer' => 'ART-002',
                'einheit' => 'Stk',
                'ean' => '4012345678901',
            ]
        ];

        $calculated = $this->service->calculateDocument('rechnung', $kopf, $positions, $adresse);

        $data = [
            'doctype' => 'rechnung',
            'id' => 1,
            'kopf' => $kopf,
            'rechnungssteller' => $rechnungssteller,
            'adresse' => $adresse,
            'bearbeiter' => $bearbeiter,
            'positionen' => $calculated['positionen'],
            'steuern' => $calculated['steuern'],
            'summen' => $calculated['summen'],
        ];

        $templatePath = __DIR__ . '/../../www/lib/rechnung/xrechnung_smarty_template.xml';
        $template = file_get_contents($templatePath);

        $smarty = new Smarty();
        $tmpDir = sys_get_temp_dir() . '/smarty_unit_test_' . uniqid();
        mkdir($tmpDir, 0777, true);
        $smarty->setCompileDir($tmpDir);
        $smarty->assign('rechnung', $data);

        $xml = $smarty->fetch('string:' . $template);

        // Check XML validity using DOMDocument
        $dom = new DOMDocument();
        $valid = $dom->loadXML($xml);
        $this->assert($valid, 'Rendered XRechnung XML is well-formed XML');

        // Check that no dummy placeholders remain
        $dummies = ['info@musterfirma.de', '0123567890', 'DE12345678', 'HIER MANUELL'];
        $foundDummy = false;
        foreach ($dummies as $d) {
            if (strpos($xml, $d) !== false) {
                $foundDummy = true;
            }
        }
        $this->assert(!$foundDummy, 'No hardcoded dummy placeholders in rendered XRechnung');

        // Verify dynamic values in XML
        $this->assert(strpos($xml, 'DE89370400440532013000') !== false, 'Contains dynamic IBAN');
        $this->assert(strpos($xml, 'BYLADEM1001') !== false, 'Contains dynamic BIC');
        $this->assert(strpos($xml, 'rechnung@openxe-tech.de') !== false, 'Contains dynamic central supplier email');
        $this->assert(strpos($xml, '04011000-12345-67') !== false, 'Contains Leitweg-ID');
        $this->assert(strpos($xml, 'PO-9988') !== false, 'Contains customer purchase order reference in OrderReference');
        $this->assert(strpos($xml, '4012345678901') !== false, 'Contains line item EAN');

        // Verify totals and line units
        $invoicedQuantities = $dom->getElementsByTagName('InvoicedQuantity');
        $this->assertEquals('HUR', $invoicedQuantities->item(0)->getAttribute('unitCode'), 'Position 1 has unitCode HUR');
        $this->assertEquals('C62', $invoicedQuantities->item(1)->getAttribute('unitCode'), 'Position 2 has unitCode C62');

        $lineExtensionAmounts = $dom->getElementsByTagName('LineExtensionAmount');
        $this->assertEquals('125.00', $lineExtensionAmounts->item(0)->nodeValue, 'LineExtensionAmount is 125.00');

        $payableAmounts = $dom->getElementsByTagName('PayableAmount');
        $this->assertEquals('145.75', $payableAmounts->item(0)->nodeValue, 'PayableAmount is 145.75');

        // Clean up temp dir
        $files = glob($tmpDir . '/*');
        foreach ($files as $f) {
            unlink($f);
        }
        rmdir($tmpDir);
    }

    /**
     * Scenario 15: Electronic invoice mandatory field validation (no silent fallbacks).
     */
    public function testElectronicInvoiceValidation()
    {
        echo "\nTest 15: Electronic Invoice Validation (EN 16931 Mandatory Fields)\n";

        // Incomplete data: missing customer country, supplier email, and payment means code (BR-49)
        $incompleteData = [
            'kopf' => [
                'name' => 'Kunde ohne Land',
                'strasse' => 'Musterweg 1',
                'plz' => '12345',
                'ort' => 'Musterstadt',
                'land' => '', // Missing!
                'zahlungsweise' => ['name' => 'unbekannt', 'code' => ''], // Missing BT-81!
            ],
            'rechnungssteller' => [
                'name' => 'Firma GmbH',
                'land' => 'DE',
                'emailadresseempfang' => '', // Missing!
            ]
        ];

        $errors = $this->service->validateElectronicInvoiceData($incompleteData);
        $this->assert(count($errors) === 3, 'Detects 3 missing mandatory fields without silent fallback');
        $this->assert(strpos(implode(' ', $errors), 'Land des Rechnungsempfaengers') !== false, 'Detects missing customer country');
        $this->assert(strpos(implode(' ', $errors), 'PEPPOL-EN16931-R020') !== false, 'Detects missing supplier email');
        $this->assert(strpos(implode(' ', $errors), 'BR-49') !== false, 'Detects missing PaymentMeansCode (BR-49)');

        // SEPA credit transfer (code 58) without payment account / IBAN (BR-61)
        $missingIbanData = [
            'kopf' => [
                'name' => 'Kunde AG',
                'strasse' => 'Musterweg 1',
                'plz' => '12345',
                'ort' => 'Musterstadt',
                'land' => 'DE',
                'zahlungsweise' => ['name' => 'rechnung', 'code' => '58'], // No konto.id!
            ],
            'rechnungssteller' => [
                'name' => 'Firma GmbH',
                'land' => 'DE',
                'emailadresseempfang' => 'buchhaltung@firma.de',
            ]
        ];
        $errorsMissingIban = $this->service->validateElectronicInvoiceData($missingIbanData);
        $this->assert(count($errorsMissingIban) === 1, 'Detects missing payment account on SEPA credit transfer');
        $this->assert(strpos($errorsMissingIban[0], 'BR-61') !== false, 'Reports BR-61 for missing IBAN on code 58');

        // Cash payment (code 10) without payment account -> valid (BR-61 only applies to credit transfers)
        $cashData = $missingIbanData;
        $cashData['kopf']['zahlungsweise'] = ['name' => 'bar', 'code' => '10'];
        $errorsCash = $this->service->validateElectronicInvoiceData($cashData);
        $this->assert(empty($errorsCash), 'Cash payment (code 10) passes validation without bank account');

        // Complete SEPA credit transfer data
        $completeData = [
            'kopf' => [
                'name' => 'Kunde AG',
                'strasse' => 'Musterweg 1',
                'plz' => '12345',
                'ort' => 'Musterstadt',
                'land' => 'DE',
                'zahlungsweise' => [
                    'name' => 'rechnung',
                    'code' => '58',
                    'konto' => ['id' => 'DE89370400440532013000', 'name' => 'Firma GmbH', 'institut' => 'BYLADEM1001'],
                ],
            ],
            'rechnungssteller' => [
                'name' => 'Firma GmbH',
                'strasse' => 'Firmenstr. 1',
                'plz' => '80331',
                'ort' => 'Muenchen',
                'land' => 'DE',
                'emailadresseempfang' => 'buchhaltung@firma.de',
            ]
        ];

        $errorsComplete = $this->service->validateElectronicInvoiceData($completeData);
        $this->assert(empty($errorsComplete), 'Passes validation when all mandatory fields and payment data are present');
    }

    /**
     * Helper to render the XRechnung Smarty template into XML + DOMDocument.
     */
    private function renderXRechnungXml(array $data): array
    {
        require_once __DIR__ . '/../../vendor/smarty/smarty/libs/Smarty.class.php';

        $templatePath = __DIR__ . '/../../www/lib/rechnung/xrechnung_smarty_template.xml';
        $template = file_get_contents($templatePath);

        $smarty = new Smarty();
        $tmpDir = sys_get_temp_dir() . '/smarty_unit_test_' . uniqid();
        mkdir($tmpDir, 0777, true);
        $smarty->setCompileDir($tmpDir);
        $smarty->assign('rechnung', $data);
        $xml = $smarty->fetch('string:' . $template);

        $files = glob($tmpDir . '/*');
        if (is_array($files)) {
            foreach ($files as $f) {
                unlink($f);
            }
        }
        rmdir($tmpDir);

        $dom = new DOMDocument();
        $valid = $dom->loadXML($xml);
        return ['xml' => $xml, 'dom' => $dom, 'valid' => $valid];
    }

    /**
     * Scenario 16: Line-level discounts and surcharges via cac:InvoiceLine/cac:AllowanceCharge (BG-27 / BG-28).
     */
    public function testLineLevelAllowanceChargeDiscounts()
    {
        echo "\nTest 16: Line-Level AllowanceCharge Discounts & Surcharges (BG-27 / BG-28)\n";

        $kopf = [
            'id' => 16,
            'belegnr' => '400016',
            'datum' => '2026-11-29',
            'waehrung' => 'EUR',
            'zahlungsweise' => [
                'name' => 'rechnung',
                'code' => '58',
                'konto' => ['id' => 'DE89370400440532013000', 'name' => 'Firma GmbH', 'institut' => 'BYLADEM1001'],
                'text' => 'Zahlbar sofort',
            ],
            'name' => 'Kunde AG',
            'strasse' => 'Testweg 1',
            'plz' => '10115',
            'ort' => 'Berlin',
            'land' => 'DE',
        ];
        $rechnungssteller = [
            'name' => 'Firma GmbH',
            'strasse' => 'Hauptstr. 1',
            'plz' => '80331',
            'ort' => 'Muenchen',
            'land' => 'DE',
            'ustid' => 'DE987654321',
            'emailadresseempfang' => 'buchhaltung@firma.de',
        ];

        $positions = [
            // Pos 1: 15% discount on 3 * 9.99 = 29.97 -> Allowance 4.50 -> LineNet 25.47
            ['id' => 1, 'menge' => 3, 'preis' => 9.99, 'rabatt' => 15, 'steuersatz' => 19.0, 'bezeichnung' => 'Rabatt-Artikel', 'einheit' => 'Stk'],
            // Pos 2: -10% (surcharge) on 2 * 50.00 = 100.00 -> Charge 10.00 -> LineNet 110.00
            ['id' => 2, 'menge' => 2, 'preis' => 50.00, 'rabatt' => -10, 'steuersatz' => 19.0, 'bezeichnung' => 'Zuschlag-Artikel', 'einheit' => 'Stk'],
            // Pos 3: Negative qty with 10% discount -> NO AllowanceCharge, PriceAmount = discounted 45.00
            ['id' => 3, 'menge' => -2, 'preis' => 50.00, 'rabatt' => 10, 'steuersatz' => 19.0, 'bezeichnung' => 'Storno-Position', 'einheit' => 'Stk'],
            // Pos 4: No discount
            ['id' => 4, 'menge' => 1, 'preis' => 20.00, 'rabatt' => 0, 'steuersatz' => 19.0, 'bezeichnung' => 'Normal-Artikel', 'einheit' => 'Stk'],
            // Pos 5: Unit-price rounding mismatch (100 * 1.05 EUR, 10% rabatt, DB stored 95.00 EUR -> diff 10.00 != 10.50)
            // Must omit MultiplierFactorNumeric and BaseAmount to satisfy PEPPOL-EN16931-R040/R041 while keeping R120 exact.
            ['id' => 5, 'menge' => 100, 'preis' => 1.05, 'rabatt' => 10, 'umsatz_netto_gesamt' => '95.00', 'steuersatz' => 19.0, 'bezeichnung' => 'Einzelpreisrundung', 'einheit' => 'Stk'],
        ];

        $calc = $this->service->calculateDocument('rechnung', $kopf, $positions);

        // Verify Pos 1 arithmetic (PEPPOL-EN16931-R041 & R120)
        $p1 = $calc['positionen'][0];
        $this->assert($p1['rabatt_ausweisen'] === true, 'Pos 1 emits BG-27 AllowanceCharge');
        $this->assert($p1['rabatt_prozent_ausweisen'] === true, 'Pos 1 emits MultiplierFactorNumeric + BaseAmount');
        $this->assert($p1['rabatt_ist_zuschlag'] === false, 'Pos 1 is Allowance (ChargeIndicator=false)');
        $this->assertEquals(29.97, $p1['rabatt_basis'], 'Pos 1 BaseAmount is 29.97');
        $this->assertEquals(4.50, $p1['rabatt_betrag'], 'Pos 1 Allowance Amount is 4.50 (R041: 29.97 * 15%)');
        $this->assertEquals(25.47, $p1['umsatz_netto_gesamt'], 'Pos 1 LineExtensionAmount is 25.47 (R120: 3 * 9.99 - 4.50)');
        $this->assertEquals(9.99, $p1['xml_price_amount'], 'Pos 1 BT-146 PriceAmount is un-discounted 9.99');

        // Verify Pos 2 surcharge (BG-28)
        $p2 = $calc['positionen'][1];
        $this->assert($p2['rabatt_ausweisen'] === true, 'Pos 2 emits BG-28 AllowanceCharge');
        $this->assert($p2['rabatt_ist_zuschlag'] === true, 'Pos 2 is Charge (ChargeIndicator=true)');
        $this->assertEquals(10.00, $p2['rabatt_betrag'], 'Pos 2 Charge Amount is 10.00');
        $this->assertEquals(110.00, $p2['umsatz_netto_gesamt'], 'Pos 2 LineExtensionAmount is 110.00');
        $this->assertEquals(50.00, $p2['xml_price_amount'], 'Pos 2 BT-146 PriceAmount is un-discounted 50.00');

        // Verify Pos 3 negative quantity avoids negative AllowanceCharge
        $p3 = $calc['positionen'][2];
        $this->assert($p3['rabatt_ausweisen'] === false, 'Pos 3 negative qty suppresses AllowanceCharge');
        $this->assertEquals(45.00, $p3['xml_price_amount'], 'Pos 3 BT-146 PriceAmount uses discounted 45.00');
        $this->assertEquals(-90.00, $p3['umsatz_netto_gesamt'], 'Pos 3 LineExtensionAmount is -90.00');

        // Verify Pos 4 no discount
        $p4 = $calc['positionen'][3];
        $this->assert($p4['rabatt_ausweisen'] === false, 'Pos 4 without discount has no AllowanceCharge');

        // Verify Pos 5 unit-price rounding mismatch (PEPPOL-EN16931-R040)
        $p5 = $calc['positionen'][4];
        $this->assert($p5['rabatt_ausweisen'] === true, 'Pos 5 emits BG-27 AllowanceCharge with actual Amount');
        $this->assert($p5['rabatt_prozent_ausweisen'] === false, 'Pos 5 omits MultiplierFactorNumeric + BaseAmount on R040 mismatch (10.00 != 10.50)');
        $this->assertEquals(10.00, $p5['rabatt_betrag'], 'Pos 5 actual Allowance Amount is 10.00');
        $this->assertEquals(95.00, $p5['umsatz_netto_gesamt'], 'Pos 5 LineExtensionAmount is 95.00');
        $this->assertEquals(1.05, $p5['xml_price_amount'], 'Pos 5 BT-146 PriceAmount is 1.05');

        // Render XML and verify UBL 2.1 structure and element ordering
        $data = [
            'doctype' => 'rechnung',
            'id' => 16,
            'kopf' => $kopf,
            'rechnungssteller' => $rechnungssteller,
            'adresse' => [],
            'positionen' => $calc['positionen'],
            'steuern' => $calc['steuern'],
            'summen' => $calc['summen'],
        ];
        $rendered = $this->renderXRechnungXml($data);
        $this->assert($rendered['valid'], 'Rendered XRechnung with AllowanceCharge is well-formed XML');

        /** @var DOMDocument $dom */
        $dom = $rendered['dom'];
        $lines = $dom->getElementsByTagName('InvoiceLine');
        $this->assertEquals(5, $lines->length, 'All 5 InvoiceLines rendered');

        // Check XSD child order on Pos 1: LineExtensionAmount -> AllowanceCharge -> Item -> Price
        $childNames = [];
        foreach ($lines->item(0)->childNodes as $child) {
            if ($child->nodeType === XML_ELEMENT_NODE) {
                $childNames[] = $child->localName;
            }
        }
        $idxLineExt = array_search('LineExtensionAmount', $childNames, true);
        $idxAllowance = array_search('AllowanceCharge', $childNames, true);
        $idxItem = array_search('Item', $childNames, true);
        $idxPrice = array_search('Price', $childNames, true);
        $this->assert(
            $idxLineExt !== false && $idxAllowance !== false && $idxItem !== false && $idxPrice !== false
            && $idxLineExt < $idxAllowance && $idxAllowance < $idxItem && $idxItem < $idxPrice,
            'Pos 1 obeys strict UBL 2.1 XSD sequence (LineExtensionAmount < AllowanceCharge < Item < Price)'
        );

        // Verify AllowanceCharge content on Pos 1 & Pos 2
        $ac1 = $lines->item(0)->getElementsByTagName('AllowanceCharge')->item(0);
        $this->assertEquals('false', $ac1->getElementsByTagName('ChargeIndicator')->item(0)->nodeValue, 'Pos 1 ChargeIndicator is false');
        $this->assertEquals('95', $ac1->getElementsByTagName('AllowanceChargeReasonCode')->item(0)->nodeValue, 'Pos 1 ReasonCode is 95');
        $this->assertEquals('15.00', $ac1->getElementsByTagName('MultiplierFactorNumeric')->item(0)->nodeValue, 'Pos 1 MultiplierFactorNumeric is 15.00');
        $this->assertEquals('4.50', $ac1->getElementsByTagName('Amount')->item(0)->nodeValue, 'Pos 1 Allowance Amount is 4.50');
        $this->assertEquals('29.97', $ac1->getElementsByTagName('BaseAmount')->item(0)->nodeValue, 'Pos 1 BaseAmount is 29.97');
        $this->assertEquals('9.9900', $lines->item(0)->getElementsByTagName('PriceAmount')->item(0)->nodeValue, 'Pos 1 XML PriceAmount is 9.9900');

        $ac2 = $lines->item(1)->getElementsByTagName('AllowanceCharge')->item(0);
        $this->assertEquals('true', $ac2->getElementsByTagName('ChargeIndicator')->item(0)->nodeValue, 'Pos 2 ChargeIndicator is true');
        $this->assertEquals(0, $ac2->getElementsByTagName('AllowanceChargeReasonCode')->length, 'Pos 2 Charge does not use Allowance code 95');
        $this->assertEquals('Zuschlag', $ac2->getElementsByTagName('AllowanceChargeReason')->item(0)->nodeValue, 'Pos 2 Reason is Zuschlag (BR-CO-24)');

        $this->assertEquals(0, $lines->item(2)->getElementsByTagName('AllowanceCharge')->length, 'Pos 3 negative qty has no AllowanceCharge');
        $this->assertEquals('45.0000', $lines->item(2)->getElementsByTagName('PriceAmount')->item(0)->nodeValue, 'Pos 3 XML PriceAmount is 45.0000');
        $this->assertEquals(0, $lines->item(3)->getElementsByTagName('AllowanceCharge')->length, 'Pos 4 has no AllowanceCharge');

        // Verify Pos 5 XML output (unit-price rounding mismatch -> Amount only, no MultiplierFactorNumeric/BaseAmount)
        $ac5 = $lines->item(4)->getElementsByTagName('AllowanceCharge')->item(0);
        $this->assertEquals('10.00', $ac5->getElementsByTagName('Amount')->item(0)->nodeValue, 'Pos 5 XML Allowance Amount is 10.00');
        $this->assertEquals(0, $ac5->getElementsByTagName('MultiplierFactorNumeric')->length, 'Pos 5 XML omits MultiplierFactorNumeric (R040)');
        $this->assertEquals(0, $ac5->getElementsByTagName('BaseAmount')->length, 'Pos 5 XML omits BaseAmount (R040)');
        $this->assertEquals('1.0500', $lines->item(4)->getElementsByTagName('PriceAmount')->item(0)->nodeValue, 'Pos 5 XML PriceAmount is 1.0500');
        $this->assertEquals('95.00', $lines->item(4)->getElementsByTagName('LineExtensionAmount')->item(0)->nodeValue, 'Pos 5 XML LineExtensionAmount is 95.00');
    }

    /**
     * Scenario 17: Hidden PDF positions, recursive BOM filtering, and orphaned tax group pruning (PR #326).
     */
    public function testHiddenPositionsAndOrphanedTaxGroups()
    {
        echo "\nTest 17: Hidden Positions, Recursive BOMs & Orphaned Tax Groups (BR-CO-10 / BR-S-08 / BR-16)\n";

        $kopf = ['waehrung' => 'EUR'];
        $positions = [
            // Visible BOM parent (hides sub-items)
            ['id' => 1, 'artikel' => 100, 'keineeinzelartikelanzeigen' => 1, 'explodiert_parent_artikel' => 0, 'ausblenden_im_pdf' => 0, 'menge' => 1, 'preis' => 200.00, 'rabatt' => 0, 'steuersatz' => 19.0, 'bezeichnung' => 'Bundle Hauptartikel'],
            // Hidden BOM child (0.00) -> should be removed
            ['id' => 2, 'artikel' => 101, 'keineeinzelartikelanzeigen' => 0, 'explodiert_parent_artikel' => 100, 'ausblenden_im_pdf' => 0, 'menge' => 2, 'preis' => 0.00, 'rabatt' => 0, 'steuersatz' => 19.0, 'bezeichnung' => 'Unterartikel Ebene 1'],
            // Nested BOM grandchild (0.00) -> should also be removed recursively
            ['id' => 3, 'artikel' => 102, 'keineeinzelartikelanzeigen' => 0, 'explodiert_parent_artikel' => 101, 'ausblenden_im_pdf' => 0, 'menge' => 1, 'preis' => 0.00, 'rabatt' => 0, 'steuersatz' => 19.0, 'bezeichnung' => 'Unterartikel Ebene 2'],
            // Hidden position with 0.00 and different tax rate (7%) -> removed + orphaned 7% tax group pruned
            ['id' => 4, 'artikel' => 103, 'keineeinzelartikelanzeigen' => 0, 'explodiert_parent_artikel' => 0, 'ausblenden_im_pdf' => 1, 'menge' => 1, 'preis' => 0.00, 'rabatt' => 0, 'steuersatz' => 7.0, 'bezeichnung' => 'Versteckte Infozeile'],
            // Hidden position WITH non-zero amount -> MUST be kept so totals still match (BR-CO-10)
            ['id' => 5, 'artikel' => 104, 'keineeinzelartikelanzeigen' => 0, 'explodiert_parent_artikel' => 0, 'ausblenden_im_pdf' => 1, 'menge' => 1, 'preis' => 50.00, 'rabatt' => 0, 'steuersatz' => 19.0, 'bezeichnung' => 'Versteckte Betragszeile'],
        ];

        $calc = $this->service->calculateDocument('rechnung', $kopf, $positions);
        $prepared = $this->service->prepareElectronicInvoiceData([
            'kopf' => $kopf,
            'positionen' => $calc['positionen'],
            'steuern' => $calc['steuern'],
            'summen' => $calc['summen'],
        ]);

        $this->assertEquals(2, count($prepared['positionen']), 'Filtered down to 2 positions (BOM parent + hidden non-zero line)');
        $this->assertEquals('Bundle Hauptartikel', $prepared['positionen'][0]['bezeichnung'], 'Re-indexed position 0 is BOM parent');
        $this->assertEquals('Versteckte Betragszeile', $prepared['positionen'][1]['bezeichnung'], 'Hidden position with non-zero amount is preserved');
        $this->assertEquals(1, count($prepared['steuern']), 'Orphaned 0.00 7% tax group pruned (BR-S-08)');
        $this->assertEquals(19.0, $prepared['steuern'][0]['prozent'], 'Remaining tax group is 19%');

        // Edge case BR-16: if all positions are hidden with 0.00, keep original list so invoice isn't empty
        $allHidden = $this->service->calculateDocument('rechnung', $kopf, [
            ['id' => 1, 'artikel' => 200, 'ausblenden_im_pdf' => 1, 'menge' => 1, 'preis' => 0.00, 'rabatt' => 0, 'steuersatz' => 19.0, 'bezeichnung' => 'Einzige Position'],
        ]);
        $preparedAllHidden = $this->service->prepareElectronicInvoiceData([
            'kopf' => $kopf,
            'positionen' => $allHidden['positionen'],
            'steuern' => $allHidden['steuern'],
            'summen' => $allHidden['summen'],
        ]);
        $this->assertEquals(1, count($preparedAllHidden['positionen']), 'BR-16: Never drops all positions from invoice');
    }

    /**
     * Scenario 18: Whitespace/NBSP trimming (PEPPOL-EN16931-R008), Buyer Contact (BT-56), Buyer ID (BT-46), direct UN/ECE codes.
     */
    public function testWhitespaceTrimmingBuyerContactAndUnitCodes()
    {
        echo "\nTest 18: NBSP Trimming, Buyer Contact (BT-56), Buyer ID (BT-46) & Direct UN/ECE Codes\n";

        $kopf = [
            'id' => 18,
            'belegnr' => '400018',
            'datum' => '2026-11-29',
            'waehrung' => 'EUR',
            'zahlungsweise' => ['name' => 'bar', 'code' => '10', 'text' => 'Bar bezahlt'],
            'kopftext' => " \xC2\xA0 \t ",
            'freitext' => "\xC2\xA0",
            'ansprechpartner' => " \xC2\xA0 Frau Erika Muster \xC2\xA0 ",
            'name' => 'Privatkunde GmbH',
            'strasse' => 'Musterstr. 5',
            'plz' => '50667',
            'ort' => 'Koeln',
            'land' => 'DE',
        ];
        $rechnungssteller = [
            'name' => 'Firma GmbH',
            'strasse' => 'Hauptstr. 1',
            'plz' => '80331',
            'ort' => 'Muenchen',
            'land' => 'DE',
            'ustid' => 'DE987654321',
            'emailadresseempfang' => 'buchhaltung@firma.de',
        ];
        $positions = [
            [
                'id' => 1,
                'menge' => 1,
                'preis' => 100.00,
                'rabatt' => 0,
                'steuersatz' => 19.0,
                'bezeichnung' => 'Produkt ohne echte Beschreibung',
                'beschreibung' => " \xC2\xA0 \n \xC2\xA0 ",
                'einheit' => 'H87',
            ],
        ];

        $calc = $this->service->calculateDocument('rechnung', $kopf, $positions);
        $data = $this->service->prepareElectronicInvoiceData([
            'doctype' => 'rechnung',
            'id' => 18,
            'kopf' => $kopf,
            'rechnungssteller' => $rechnungssteller,
            'adresse' => [], // No kundennummer!
            'positionen' => $calc['positionen'],
            'steuern' => $calc['steuern'],
            'summen' => $calc['summen'],
        ]);

        $this->assertEquals('', $data['positionen'][0]['beschreibung'], 'NBSP-only position description trimmed to empty');
        $this->assertEquals('', $data['kopf']['kopftext'], 'NBSP-only kopftext trimmed to empty');
        $this->assertEquals('Frau Erika Muster', $data['kopf']['ansprechpartner'], 'Buyer contact trimmed cleanly');

        $rendered = $this->renderXRechnungXml($data);
        $this->assert($rendered['valid'], 'Rendered XML is well-formed');

        /** @var DOMDocument $dom */
        $dom = $rendered['dom'];

        // Verify no empty Note or Description emitted (PEPPOL-EN16931-R008)
        $line = $dom->getElementsByTagName('InvoiceLine')->item(0);
        $this->assertEquals(0, $line->getElementsByTagName('Note')->length, 'No empty InvoiceLine/Note emitted for NBSP-only beschreibung');
        $this->assertEquals(0, $line->getElementsByTagName('Description')->length, 'No empty Item/Description emitted for NBSP-only beschreibung');

        // Verify BT-46 omitted when kundennummer missing, and BT-56 Contact emitted
        $customerParty = $dom->getElementsByTagName('AccountingCustomerParty')->item(0);
        $this->assertEquals(0, $customerParty->getElementsByTagName('PartyIdentification')->length, 'BT-46 PartyIdentification omitted when kundennummer is empty');
        $customerContacts = $customerParty->getElementsByTagName('Contact');
        $this->assertEquals(1, $customerContacts->length, 'BT-56 Buyer Contact emitted');
        $this->assertEquals('Frau Erika Muster', $customerContacts->item(0)->getElementsByTagName('Name')->item(0)->nodeValue, 'BT-56 Buyer Contact Name matches ansprechpartner');

        // Verify direct UN/ECE Rec 20 codes
        $this->assertEquals('H87', $this->service->determineUnitCode('H87'), 'Direct UN/ECE code H87 preserved');
        $this->assertEquals('KGM', $this->service->determineUnitCode('KGM'), 'Direct UN/ECE code KGM preserved');
        $this->assertEquals('MTR', $this->service->determineUnitCode('MTR'), 'Direct UN/ECE code MTR preserved');
        $this->assertEquals('LTR', $this->service->determineUnitCode('LTR'), 'Direct UN/ECE code LTR preserved');
        $this->assertEquals('WEE', $this->service->determineUnitCode('WEE'), 'Direct UN/ECE code WEE preserved');
        $this->assertEquals('XPP', $this->service->determineUnitCode('XPP'), 'Direct UN/ECE code XPP preserved');
    }

    /**
     * Scenario 19: Robustness against unknown payment method exceptions (P1-1), optional/excluded XML filtering (P1-2),
     * NBSP-only mandatory fields (P2-2), and central UNTDID4461 CreditTransfer registry lookup (P2-1).
     */
    public function testRobustnessUnknownPaymentMethodOptionalPositionsAndNbspMandatory()
    {
        echo "\nTest 19: Unknown PaymentMethod Exception, Optional/Excluded Lines & NBSP Mandatory Validation\n";

        require_once __DIR__ . '/../../classes/Modules/PaymentMethod/Data/PaymentMethodData.php';

        // 1) Mock app where PaymentMethodService::getFromShortname() throws an exception (legacy/unknown payment method)
        $mockApp = new stdClass();
        $mockApp->DB = new class {
            public function SelectRow($sql) {
                if (strpos($sql, 'FROM `rechnung`') !== false) {
                    return [
                        'id' => 99,
                        'belegnr' => '400099',
                        'datum' => '2026-11-30',
                        'waehrung' => 'EUR',
                        'zahlungsweise' => 'legacy_unbekannt',
                        'name' => 'Test Kunde',
                        'strasse' => 'Weg 1',
                        'plz' => '10115',
                        'ort' => 'Berlin',
                        'land' => 'DE',
                    ];
                }
                return [];
            }
            public function Select($sql) {
                return '';
            }
            public function SelectArr($sql) {
                return [
                    ['id' => 1, 'menge' => 1, 'preis' => 100.00, 'rabatt' => 0, 'steuersatz' => 19.0, 'bezeichnung' => 'Pos 1'],
                ];
            }
        };
        $mockApp->Container = new class {
            public function get($name) {
                return new class {
                    public function getFromShortname($shortname) {
                        throw new RuntimeException("Payment method {$shortname} not found");
                    }
                };
            }
        };
        $mockApp->erp = new class {
            public function Firmendaten($key) {
                $map = ['name' => 'Firma GmbH', 'land' => 'DE', 'emailadresseempfang' => 'info@firma.de'];
                return $map[$key] ?? '';
            }
            public function getZahlungsweisenUNTDID4461codes() {
                return [
                    '58' => ['name' => 'SEPA-Ueberweisung', 'type' => \Xentral\Modules\PaymentMethod\Data\PaymentMethodData::PaymentMethodClassCreditTransfer],
                    '99' => ['name' => 'Custom CT', 'type' => \Xentral\Modules\PaymentMethod\Data\PaymentMethodData::PaymentMethodClassCreditTransfer],
                    '10' => ['name' => 'Bar', 'type' => \Xentral\Modules\PaymentMethod\Data\PaymentMethodData::PaymentMethodClassNone],
                ];
            }
            public function Zahlungsweisetext($doctype, $id) {
                return '';
            }
        };

        $mockService = new DocumentDataService($mockApp);
        $belegData = $mockService->getBelegData('rechnung', 99);
        $this->assertEquals('', $belegData['kopf']['zahlungsweise']['code'], 'P1-1: Unknown payment method does not crash getBelegData(), falls back to empty code');
        $validationErrors = $mockService->validateElectronicInvoiceData($belegData);
        $this->assert(strpos(implode(' ', $validationErrors), 'BR-49') !== false, 'P1-1: Validation cleanly reports BR-49 instead of throwing HTTP 500');

        // 2) Registry-driven BR-61 check (custom credit transfer code '99' from registry requires IBAN)
        $belegData['kopf']['zahlungsweise'] = ['name' => 'custom_ct', 'code' => '99'];
        $customCtErrors = $mockService->validateElectronicInvoiceData($belegData);
        $this->assert(count($customCtErrors) === 1 && strpos($customCtErrors[0], 'BR-61') !== false, 'P2-1: Registry CreditTransfer code triggers BR-61 when IBAN missing');

        // 3) Optional & nicht_einrechnen positions excluded from XML lines so sum matches BT-106 (BR-CO-10)
        $kopf = ['waehrung' => 'EUR'];
        $positions = [
            ['id' => 1, 'menge' => 1, 'preis' => 100.00, 'rabatt' => 0, 'steuersatz' => 19.0, 'bezeichnung' => 'Hauptposition'],
            ['id' => 2, 'menge' => 1, 'preis' => 50.00, 'rabatt' => 0, 'steuersatz' => 19.0, 'optional' => 1, 'bezeichnung' => 'Optionale Position'],
            ['id' => 3, 'menge' => 1, 'preis' => 30.00, 'rabatt' => 0, 'steuersatz' => 19.0, 'nicht_einrechnen' => 1, 'bezeichnung' => 'Nicht einrechnen'],
        ];
        $calc = $this->service->calculateDocument('rechnung', $kopf, $positions);
        $prepared = $this->service->prepareElectronicInvoiceData([
            'kopf' => $kopf,
            'positionen' => $calc['positionen'],
            'steuern' => $calc['steuern'],
            'summen' => $calc['summen'],
        ]);
        $this->assertEquals(1, count($prepared['positionen']), 'P1-2: optional and nicht_einrechnen positions dropped from XML InvoiceLines (BR-CO-10)');
        $this->assertEquals(100.00, $prepared['positionen'][0]['umsatz_netto_gesamt'], 'P1-2: Remaining XML line sum equals BT-106 (100.00)');

        // 4) NBSP-only mandatory fields rejected by validateElectronicInvoiceData() (PEPPOL-EN16931-R008)
        $nbspData = [
            'kopf' => [
                'name' => "\xC2\xA0",
                'strasse' => " \xC2\xA0 ",
                'plz' => '10115',
                'ort' => 'Berlin',
                'land' => 'DE',
                'zahlungsweise' => ['name' => 'bar', 'code' => '10'],
            ],
            'rechnungssteller' => [
                'name' => 'Firma GmbH',
                'land' => 'DE',
                'emailadresseempfang' => "\xC2\xA0",
            ],
        ];
        $nbspErrors = $this->service->validateElectronicInvoiceData($nbspData);
        $this->assertEquals(3, count($nbspErrors), 'P2-2: Rejects NBSP-only mandatory fields (name, strasse, emailadresseempfang)');
    }

    /**
     * Test 20: PR #331 Review Regressions (unit-price rounding with DB net, missing DB net 0.75 - 10%, excluded-only lines)
     */
    private function testPr331RoundingAndExcludedOnlyPositions()
    {
        echo "\nTest 20: PR #331 Rounding & Excluded-Only Regressions\n";

        // 1) Stored DB line net with unit-price rounding (preisberechnung = 3):
        //    100 x 0.01 EUR with 5% discount -> DB stores 1.00 EUR line net.
        //    XML must NOT emit PriceAmount=0.0095 without AllowanceCharge (100 * 0.0095 = 0.95 != 1.00).
        $kopf = [
            'belegnr' => '400020',
            'datum' => '2026-12-01',
            'waehrung' => 'EUR',
            'ust_befreit' => 0,
            'name' => 'Kunde GmbH',
            'strasse' => 'Teststr. 1',
            'plz' => '10115',
            'ort' => 'Berlin',
            'land' => 'DE',
            'zahlungsweise' => ['name' => 'bar', 'code' => '10'],
        ];
        $positionsCase1 = [
            [
                'id' => 1,
                'menge' => 100,
                'preis' => 0.01,
                'rabatt' => 5,
                'steuersatz' => 19.0,
                'umsatz_netto_gesamt' => 1.00,
                'bezeichnung' => 'Kleinteil (preisberechnung=3)',
                'einheit' => 'Stk',
            ],
        ];
        $calc1 = $this->service->calculateDocument('rechnung', $kopf, $positionsCase1);
        $pos1 = $calc1['positionen'][0];
        $this->assertEquals(1.00, $pos1['umsatz_netto_gesamt'], 'Case 1: Stored DB line net 1.00 is preserved');
        $this->assertEquals(false, $pos1['rabatt_ausweisen'], 'Case 1: No AllowanceCharge emitted when diff == 0.00');
        $this->assertEquals(0.01, $pos1['xml_price_amount'], 'Case 1: XML PriceAmount matches effective unit price 0.01 (not 0.0095)');

        $seller = [
            'name' => 'Seller GmbH',
            'strasse' => 'Str 1',
            'plz' => '80331',
            'ort' => 'Muenchen',
            'land' => 'DE',
            'ustid' => 'DE123456789',
            'steuernummer' => '143/123/45678',
            'emailadresseempfang' => 're@seller.de',
        ];
        $beleg1 = [
            'kopf' => $kopf,
            'rechnungssteller' => $seller,
            'adresse' => ['kundennummer' => 'K1'],
            'positionen' => $calc1['positionen'],
            'steuern' => $calc1['steuern'],
            'summen' => $calc1['summen'],
        ];
        $beleg1 = $this->service->prepareElectronicInvoiceData($beleg1);
        $rendered1 = $this->renderXRechnungXml($beleg1);
        $this->assert($rendered1['valid'], 'Case 1 XML: Rendered XRechnung is well-formed XML');
        $xpath1 = new DOMXPath($rendered1['dom']);
        $xpath1->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $xpath1->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $xmlQty1 = (float)$xpath1->evaluate('string(//cac:InvoiceLine[1]/cbc:InvoicedQuantity)');
        $xmlPrice1 = (float)$xpath1->evaluate('string(//cac:InvoiceLine[1]/cac:Price/cbc:PriceAmount)');
        $xmlLineNet1 = (float)$xpath1->evaluate('string(//cac:InvoiceLine[1]/cbc:LineExtensionAmount)');
        $xmlAcCount1 = (int)$xpath1->evaluate('count(//cac:InvoiceLine[1]/cac:AllowanceCharge)');
        $this->assertEquals(0, $xmlAcCount1, 'Case 1 XML: No line AllowanceCharge emitted');
        $this->assertEquals($xmlLineNet1, round($xmlQty1 * $xmlPrice1, 2), 'Case 1 XML: InvoicedQuantity * PriceAmount equals LineExtensionAmount (PEPPOL-EN16931-R120)');

        // 2) Missing stored DB line net (1 x 0.75 EUR, 10% discount) -> must stay 0.68 EUR (not 0.67 EUR),
        //    both for rechnung and bestellung, with allowance 0.07 and omitted MultiplierFactorNumeric/BaseAmount.
        $positionsCase2 = [
            [
                'id' => 2,
                'menge' => 1,
                'preis' => 0.75,
                'rabatt' => 10,
                'steuersatz' => 19.0,
                'bezeichnung' => 'Artikel 0,75 EUR -10%',
                'einheit' => 'Stk',
            ],
        ];
        $calc2 = $this->service->calculateDocument('rechnung', $kopf, $positionsCase2);
        $pos2 = $calc2['positionen'][0];
        $this->assertEquals(0.68, $pos2['umsatz_netto_gesamt'], 'Case 2 (rechnung): 1 x 0.75 - 10% without DB net yields 0.68 (matches base fba45a5fb)');
        $this->assertEquals(0.75, $pos2['xml_price_amount'], 'Case 2: XML PriceAmount is undiscounted 0.75');
        $this->assertEquals(true, $pos2['rabatt_ausweisen'], 'Case 2: AllowanceCharge is emitted');
        $this->assertEquals(0.07, $pos2['rabatt_betrag'], 'Case 2: Allowance amount derived as 0.75 - 0.68 = 0.07');
        $this->assertEquals(false, $pos2['rabatt_prozent_ausweisen'], 'Case 2: Percentage omitted because round(0.75 * 10%, 2) = 0.08 != 0.07 (R040)');

        $calc2Order = $this->service->calculateDocument('bestellung', $kopf, $positionsCase2);
        $this->assertEquals(0.68, $calc2Order['positionen'][0]['umsatz_netto_gesamt'], 'Case 2 (bestellung): 1 x 0.75 - 10% yields 0.68');

        $beleg2 = [
            'kopf' => $kopf,
            'rechnungssteller' => $seller,
            'adresse' => ['kundennummer' => 'K1'],
            'positionen' => $calc2['positionen'],
            'steuern' => $calc2['steuern'],
            'summen' => $calc2['summen'],
        ];
        $beleg2 = $this->service->prepareElectronicInvoiceData($beleg2);
        $rendered2 = $this->renderXRechnungXml($beleg2);
        $this->assert($rendered2['valid'], 'Case 2 XML: Rendered XRechnung is well-formed XML');
        $xpath2 = new DOMXPath($rendered2['dom']);
        $xpath2->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $xpath2->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $xmlQty2 = (float)$xpath2->evaluate('string(//cac:InvoiceLine[1]/cbc:InvoicedQuantity)');
        $xmlPrice2 = (float)$xpath2->evaluate('string(//cac:InvoiceLine[1]/cac:Price/cbc:PriceAmount)');
        $xmlAllow2 = (float)$xpath2->evaluate('string(//cac:InvoiceLine[1]/cac:AllowanceCharge/cbc:Amount)');
        $xmlLineNet2 = (float)$xpath2->evaluate('string(//cac:InvoiceLine[1]/cbc:LineExtensionAmount)');
        $xmlPctCount2 = (int)$xpath2->evaluate('count(//cac:InvoiceLine[1]/cac:AllowanceCharge/cbc:MultiplierFactorNumeric)');
        $xmlBaseCount2 = (int)$xpath2->evaluate('count(//cac:InvoiceLine[1]/cac:AllowanceCharge/cbc:BaseAmount)');
        $this->assertEquals(0, $xmlPctCount2, 'Case 2 XML: MultiplierFactorNumeric omitted when percent rounding differs');
        $this->assertEquals(0, $xmlBaseCount2, 'Case 2 XML: BaseAmount omitted when percent rounding differs');
        $this->assertEquals($xmlLineNet2, round(($xmlQty2 * $xmlPrice2) - $xmlAllow2, 2), 'Case 2 XML: Quantity * PriceAmount - Allowance == LineExtensionAmount (0.68)');

        // 3) Single position marked nicht_einrechnen (50 EUR): must be removed from XML lines and trigger BR-16 validation error
        $positionsCase3 = [
            [
                'id' => 3,
                'menge' => 1,
                'preis' => 50.00,
                'rabatt' => 0,
                'steuersatz' => 19.0,
                'nicht_einrechnen' => 1,
                'bezeichnung' => 'Nur Info-Position',
            ],
        ];
        $calc3 = $this->service->calculateDocument('rechnung', $kopf, $positionsCase3);
        $this->assertEquals(0.00, $calc3['summen']['line_extension_amount'], 'Case 3: Header net sum is 0.00 for excluded-only position');
        $prepared3 = $this->service->prepareElectronicInvoiceData([
            'kopf' => $kopf,
            'rechnungssteller' => ['name' => 'Seller GmbH', 'land' => 'DE', 'emailadresseempfang' => 're@seller.de'],
            'positionen' => $calc3['positionen'],
            'steuern' => $calc3['steuern'],
            'summen' => $calc3['summen'],
        ]);
        $this->assertEquals(0, count($prepared3['positionen']), 'Case 3: Excluded-only 50 EUR position is dropped from XML lines (never retained with 0 EUR header)');
        $errors3 = $this->service->validateElectronicInvoiceData($prepared3);
        $this->assert(strpos(implode(' ', $errors3), 'BR-16') !== false, 'Case 3: Validation rejects invoice without billable lines (BR-16)');

        // 4) Inconsistent DB-stored line nets that cannot satisfy PEPPOL-EN16931-R120 must be rejected by validation
        $inconsistentCases = [
            'qty 300 x 0.01 with DB net 1.00 (unrepresentable at 4 decimals)' => [
                'id' => 4, 'menge' => 300, 'preis' => 0.01, 'rabatt' => 0, 'steuersatz' => 19.0,
                'umsatz_netto_gesamt' => 1.00, 'bezeichnung' => 'R120-300',
            ],
            'qty 1 x 10.00 with negative DB net -5.00' => [
                'id' => 5, 'menge' => 1, 'preis' => 10.00, 'rabatt' => 0, 'steuersatz' => 19.0,
                'umsatz_netto_gesamt' => -5.00, 'bezeichnung' => 'R120-NegNet',
            ],
            'qty 0 with non-zero DB net 5.00' => [
                'id' => 6, 'menge' => 0, 'preis' => 0.00, 'rabatt' => 0, 'steuersatz' => 19.0,
                'umsatz_netto_gesamt' => 5.00, 'bezeichnung' => 'R120-ZeroQty',
            ],
        ];
        foreach ($inconsistentCases as $label => $badPos) {
            $calcBad = $this->service->calculateDocument('rechnung', $kopf, [$badPos]);
            $preparedBad = $this->service->prepareElectronicInvoiceData([
                'kopf' => $kopf,
                'rechnungssteller' => $seller,
                'positionen' => $calcBad['positionen'],
                'steuern' => $calcBad['steuern'],
                'summen' => $calcBad['summen'],
            ]);
            $errorsBad = $this->service->validateElectronicInvoiceData($preparedBad);
            $this->assert(
                strpos(implode(' ', $errorsBad), 'PEPPOL-EN16931-R120') !== false,
                'Case 4 R120 guard rejects inconsistent line: ' . $label
            );
        }
    }
}

$test = new DocumentDataServiceTest();
$test->run();
