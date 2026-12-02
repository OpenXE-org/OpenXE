<?php

namespace Xentral\Components\Document;

use Exception;
use Xentral\Modules\PaymentMethod\Data\PaymentMethodData;

/**
 * Standardized Document Data and Calculation Service.
 *
 * Implements EN 16931 (XRechnung / ZUGFeRD) compliant arithmetic and provides a
 * unified, precalculated document data model (Single Source of Truth) for:
 * - PDF generation (FPDF)
 * - E-Invoicing (XRechnung UBL, ZUGFeRD / Factur-X CII)
 * - EDI / EDIFACT
 * - Online shop exports
 * - Remote / REST APIs
 *
 * Replaces redundant, conflicting calculation loops across disparate modules.
 */
class DocumentDataService
{
    /**
     * Supported standard document types.
     */
    public const SUPPORTED_DOCTYPES = [
        'rechnung',
        'gutschrift',
        'auftrag',
        'angebot',
        'bestellung',
        'anfrage',
        'preisanfrage',
        'proformarechnung',
    ];

    /**
     * Document type configuration registry.
     */
    public const DOCTYPE_CONFIG = [
        'rechnung' => [
            'table' => 'rechnung',
            'positions_table' => 'rechnung_position',
            'parent_field' => 'rechnung',
            'has_prices' => true,
        ],
        'gutschrift' => [
            'table' => 'gutschrift',
            'positions_table' => 'gutschrift_position',
            'parent_field' => 'gutschrift',
            'has_prices' => true,
        ],
        'auftrag' => [
            'table' => 'auftrag',
            'positions_table' => 'auftrag_position',
            'parent_field' => 'auftrag',
            'has_prices' => true,
        ],
        'angebot' => [
            'table' => 'angebot',
            'positions_table' => 'angebot_position',
            'parent_field' => 'angebot',
            'has_prices' => true,
        ],
        'bestellung' => [
            'table' => 'bestellung',
            'positions_table' => 'bestellung_position',
            'parent_field' => 'bestellung',
            'has_prices' => true,
        ],
        'anfrage' => [
            'table' => 'anfrage',
            'positions_table' => 'anfrage_position',
            'parent_field' => 'anfrage',
            'has_prices' => false,
        ],
        'preisanfrage' => [
            'table' => 'preisanfrage',
            'positions_table' => 'preisanfrage_position',
            'parent_field' => 'preisanfrage',
            'has_prices' => false,
        ],
        'proformarechnung' => [
            'table' => 'proformarechnung',
            'positions_table' => 'proformarechnung_position',
            'parent_field' => 'proformarechnung',
            'has_prices' => true,
        ],
    ];

    /**
     * Aliases mapped to canonical document types.
     */
    public const DOCTYPE_ALIASES = [
        'proforma' => 'proformarechnung',
        'creditnote' => 'gutschrift',
        'invoice' => 'rechnung',
        'order' => 'auftrag',
        'offer' => 'angebot',
        'quote' => 'angebot',
        'purchaseorder' => 'bestellung',
    ];

    /** @var \ApplicationCore */
    protected $app;

    /**
     * @param \ApplicationCore $app
     */
    public function __construct($app)
    {
        $this->app = $app;
    }

    /**
     * Check if a document type is supported by the registry.
     *
     * @param string $doctype
     * @return bool
     */
    public static function isSupportedDocType(string $doctype): bool
    {
        $doctype = strtolower(trim($doctype));
        $canonical = self::DOCTYPE_ALIASES[$doctype] ?? $doctype;
        return isset(self::DOCTYPE_CONFIG[$canonical]);
    }

    /**
     * Get list of all supported canonical document types.
     *
     * @return array
     */
    public static function getSupportedDocTypes(): array
    {
        return self::SUPPORTED_DOCTYPES;
    }

    /**
     * Retrieve complete, standardized document data including canonical calculations.
     *
     * @param string $doctype Document type ('rechnung', 'gutschrift', 'auftrag', 'angebot', 'bestellung', etc.)
     * @param int $id Document ID
     * @param array $options Optional calculation flags
     * @return array Standardized document array
     * @throws Exception If document is not found or invalid
     */
    public function getBelegData(string $doctype, int $id, array $options = []): array
    {
        $doctype = strtolower(trim($doctype));
        $doctype = self::DOCTYPE_ALIASES[$doctype] ?? $doctype;

        if ($id <= 0 || !isset(self::DOCTYPE_CONFIG[$doctype])) {
            throw new Exception("Unsupported or invalid document type: {$doctype} #{$id}");
        }

        $config = self::DOCTYPE_CONFIG[$doctype];
        $table = $config['table'];
        $positionsTable = $config['positions_table'];
        $parentField = $config['parent_field'];

        // 1. Fetch document header
        $kopf = $this->app->DB->SelectRow("SELECT * FROM `{$table}` WHERE `id` = " . (int)$id . " LIMIT 1");
        if (empty($kopf)) {
            throw new Exception("Document {$doctype} #{$id} not found.");
        }

        // 2. Fetch company / seller data (Rechnungssteller)
        $rechnungssteller = $this->getCompanyData();

        // 3. Fetch recipient / customer address (Adresse)
        $adresseId = (int)($kopf['adresse'] ?? 0);
        $adresse = [];
        if ($adresseId > 0) {
            $adresse = $this->app->DB->SelectRow("SELECT * FROM `adresse` WHERE `id` = {$adresseId} LIMIT 1") ?: [];
        }

        // 4. Fetch linked documents if available
        $auftrag = [];
        $auftragId = (int)($kopf['auftragid'] ?? ($kopf['auftrag'] ?? 0));
        if ($auftragId > 0) {
            $auftrag = $this->app->DB->SelectRow("SELECT * FROM `auftrag` WHERE `id` = {$auftragId} LIMIT 1") ?: [];
        }

        $lieferschein = [];
        $lieferscheinId = (int)($kopf['lieferschein'] ?? 0);
        if ($lieferscheinId > 0) {
            $lieferschein = $this->app->DB->SelectRow("SELECT * FROM `lieferschein` WHERE `id` = {$lieferscheinId} LIMIT 1") ?: [];
        }

        $rechnung = [];
        $rechnungId = (int)($kopf['rechnungid'] ?? ($kopf['rechnung'] ?? 0));
        if ($rechnungId > 0) {
            $rechnung = $this->app->DB->SelectRow("SELECT * FROM `rechnung` WHERE `id` = {$rechnungId} LIMIT 1") ?: [];
        }

        $angebot = [];
        $angebotId = (int)($kopf['angebotid'] ?? ($kopf['angebot'] ?? 0));
        if ($angebotId > 0) {
            $angebot = $this->app->DB->SelectRow("SELECT * FROM `angebot` WHERE `id` = {$angebotId} LIMIT 1") ?: [];
        }

        // 4b. Fetch linked clerk / contact person (Bearbeiter)
        $bearbeiter = [];
        $bearbeiterId = (int)($kopf['bearbeiterid'] ?? 0);
        if ($bearbeiterId > 0) {
            $bearbeiter = $this->app->DB->SelectRow(
                "SELECT id, name, vorname, email, telefon, telefax FROM `adresse` WHERE `id` = {$bearbeiterId} LIMIT 1"
            ) ?: [];
        }

        // Header additions for specific doctypes
        if ($doctype === 'rechnung') {
            $kopf['internet_bestellnummer'] = (string)$this->app->DB->Select(
                "SELECT a.internet FROM rechnung r LEFT JOIN auftrag a ON a.id = r.auftragid WHERE r.id = " . (int)$id . " LIMIT 1"
            );
        }

        // Map payment means code according to UNCL4461 (graceful fallback if payment method is missing/legacy)
        $zahlungsweiseName = (string)($kopf['zahlungsweise'] ?? '');
        $zahlungsweiseData = null;
        if ($zahlungsweiseName !== '' && isset($this->app->Container) && method_exists($this->app->Container, 'get')) {
            try {
                $paymentMethodService = $this->app->Container->get('PaymentMethodService');
                if ($paymentMethodService && method_exists($paymentMethodService, 'getFromShortname')) {
                    $zahlungsweiseData = $paymentMethodService->getFromShortname($zahlungsweiseName);
                }
            } catch (\Throwable $e) {
                $zahlungsweiseData = null;
            }
        }
        $paymentCode = (string)($zahlungsweiseData['UNTDID4461'] ?? '');
        $kopf['zahlungsweise'] = [
            'name' => $zahlungsweiseName,
            'code' => $paymentCode,
        ];

        // Add payment account for credit transfer payment methods
        $untdidCodes = (isset($this->app->erp) && method_exists($this->app->erp, 'getZahlungsweisenUNTDID4461codes'))
            ? $this->app->erp->getZahlungsweisenUNTDID4461codes()
            : [];
        if (
            $paymentCode !== ''
            && $this->isCreditTransferPaymentCode($paymentCode, $untdidCodes)
            && !empty($zahlungsweiseData['konto'])
        ) {
            $payment_account = $this->app->erp->getPaymentAccount($zahlungsweiseData['konto']);
            if (!empty($payment_account)) {
                $kopf['zahlungsweise']['konto'] = $payment_account;
            }
        }

        // Get generated text for payment terms
        $paymenttext = $this->app->erp->Zahlungsweisetext($doctype, $id);
        $kopf['zahlungsweise']['text'] = $paymenttext;

        // Calculate due date if available
        if (!empty($kopf['datum']) && isset($kopf['zahlungszieltage']) && $kopf['zahlungszieltage'] !== '') {
            $days = (int)$kopf['zahlungszieltage'];
            $kopf['faelligkeitsdatum'] = date('Y-m-d', strtotime($kopf['datum'] . " + {$days} days"));
        }

        // 5. Fetch positions via standardized query across all document types
        $positions = $this->app->DB->SelectArr(
            "SELECT p.*, a.nummer AS artikelnummer, a.ean, a.herstellernummer, a.hersteller, a.keineeinzelartikelanzeigen, IFNULL(NULLIF(p.einheit, ''), a.einheit) AS einheit FROM `{$positionsTable}` p LEFT JOIN `artikel` a ON a.id = p.artikel WHERE p.`{$parentField}` = " . (int)$id . " ORDER BY p.sort ASC, p.id ASC"
        ) ?: [];
        if (empty($positions)) {
            $positions = $this->app->DB->SelectArr(
                "SELECT * FROM `{$positionsTable}` WHERE `{$parentField}` = " . (int)$id . " ORDER BY sort ASC, id ASC"
            ) ?: [];
        }

        // 6. Calculate positions, taxes, and monetary totals using EN 16931 rules
        $calculated = $this->calculateDocument($doctype, $kopf, $positions, $adresse, $options);

        // 7. Assemble standardized result structure
        $result = [
            'doctype' => $doctype,
            'id' => $id,
            'rechnungssteller' => $rechnungssteller,
            'kopf' => $kopf,
            'adresse' => $adresse,
            'bearbeiter' => $bearbeiter,
            'auftrag' => $auftrag,
            'lieferschein' => $lieferschein,
            'rechnung' => $rechnung,
            'angebot' => $angebot,
            'positionen' => $calculated['positionen'],
            'steuern' => $calculated['steuern'],
            'summen' => $calculated['summen'],
            'summen_nach_steuersatz' => $calculated['summen_nach_steuersatz'],
            'rabatt_vorhanden' => $calculated['rabatt_vorhanden'],

            // Backwards-compatible aliases for legacy Smarty templates and reports
            'umsatz_brutto_gesamt' => $calculated['summen']['tax_inclusive_amount'],
            'steuer_gesamt' => $calculated['summen']['tax_total_amount'],
            'umsatz_netto_gesamt' => $calculated['summen']['line_extension_amount'],
        ];

        return $result;
    }

    /**
     * Calculate line amounts, VAT category breakdown, and document totals compliant with EN 16931.
     *
     * Semantic Rules:
     * - BT-131 (Invoice line net amount): round(quantity * (price - discount), 2)
     * - BT-106 (Sum of invoice line net amount): sum(BT-131)
     * - BT-116 (VAT category taxable amount): sum(BT-131 for category)
     * - BT-117 (VAT category tax amount): round(BT-116 * (rate / 100), 2)
     * - BT-110 (Invoice total VAT amount): sum(BT-117)
     * - BT-112 (Invoice total amount with VAT): BT-106 - allowances + charges + BT-110
     * - BT-115 (Amount due for payment): BT-112 - prepaid + rounding
     *
     * @param string $doctype
     * @param array $kopf
     * @param array $positions
     * @param array $adresse
     * @param array $options
     * @return array
     */
    public function calculateDocument(string $doctype, array $kopf, array $positions, array $adresse = [], array $options = []): array
    {
        $taxExempt = !empty($kopf['ust_befreit']) || (!empty($adresse['ust_befreit']) && empty($kopf['mitumsatzsteuer']));

        $processedPositions = [];
        $taxGroups = [];
        $lineExtensionAmount = 0.0;
        $optionalNetto = 0.0;
        $optionalSteuer = 0.0;
        $rabattused = false;

        foreach ($positions as $index => $pos) {
            $posId = (int)($pos['id'] ?? 0);
            $menge = (float)($pos['menge'] ?? 1);
            $rawPrice = (float)($pos['preis'] ?? 0);
            $rabatt = (float)($pos['rabatt'] ?? 0);
            $isOptional = !empty($pos['optional']);
            $isExcluded = !empty($pos['nicht_einrechnen']);

            // Determine tax rate and text
            $steuersatz = null;
            $steuertext = '';
            $erloes = '';
            if (isset($this->app->erp) && method_exists($this->app->erp, 'GetSteuerPosition') && $posId > 0) {
                $this->app->erp->GetSteuerPosition($doctype, $posId, $steuersatz, $steuertext, $erloes);
            }
            if ($steuersatz === null || $steuersatz === '' || $steuersatz < 0) {
                $steuersatz = (float)($pos['steuersatz'] ?? 0);
            } else {
                $steuersatz = (float)$steuersatz;
            }
            if ($taxExempt) {
                $steuersatz = 0.0;
            }

            // Determine tax category code according to EN 16931 UNCL5305
            $taxCategory = $this->determineTaxCategory($steuersatz, $pos, $kopf, $taxExempt);

            // Calculate unit net price after line discount (BT-146) and EN 16931 line allowance/charge (BG-27 / BG-28)
            $rawPriceRounded = round($rawPrice, 4);
            $netPriceUnit = $rawPrice;
            if ($rabatt != 0.0) {
                if ($rabatt > 0.0) {
                    $rabattused = true;
                }
                $netPriceUnit = $rawPrice * (1.0 - ($rabatt / 100.0));
            }
            // Retain precision for unit price (up to 4 decimals allowed by EN 16931)
            $netPriceUnitRounded = round($netPriceUnit, 4);

            $hasDbLineNet = isset($pos['umsatz_netto_gesamt'])
                && $pos['umsatz_netto_gesamt'] !== ''
                && $pos['umsatz_netto_gesamt'] !== null
                && (float)$pos['umsatz_netto_gesamt'] != 0.0;

            $rabattAusweisen = false;
            $rabattProzentAusweisen = false;
            $rabattIstZuschlag = false;
            $rabattProzent = 0.0;
            $rabattBasis = 0.0;
            $rabattBetrag = 0.0;

            // Determine authoritative line net amount (BT-131):
            // - Preserve DB umsatz_netto_gesamt when present so XML matches PDF/DB exactly.
            // - Otherwise compute round(quantity * netPriceUnitRounded, 2) identically to base OpenXE
            //   (e.g. 1 * 0.75 with 10% discount = 0.68, not 0.67 from pre-rounding the discount amount).
            if ($hasDbLineNet) {
                $lineNetAmount = round((float)$pos['umsatz_netto_gesamt'], 2);
            } else {
                $lineNetAmount = round($menge * $netPriceUnitRounded, 2);
            }

            // Emit line-level AllowanceCharge (BG-27/BG-28) only when quantity > 0 and unit price > 0
            // so BaseAmount and Amount are strictly positive (EN 16931 / PEPPOL-EN16931-R040/R041/R120).
            // Derive the allowance/charge amount directly as the difference to rabattBasis so both
            // DB-stored and calculated lines satisfy R120 without altering lineNetAmount.
            if ($rabatt != 0.0 && $menge > 0.0 && $rawPrice > 0.0) {
                $rabattBasis = round($menge * $rawPriceRounded, 2);
                $rabattProzent = round(abs($rabatt), 2);
                $rabattIstZuschlag = ($rabatt < 0.0);
                $diff = $rabattIstZuschlag
                    ? round($lineNetAmount - $rabattBasis, 2)
                    : round($rabattBasis - $lineNetAmount, 2);
                if ($diff > 0.0) {
                    $rabattBetrag = $diff;
                    $rabattAusweisen = true;
                    // Only emit MultiplierFactorNumeric + BaseAmount if Amount matches BaseAmount * Percent / 100
                    // (PEPPOL-EN16931-R040/R041). When rounding causes a 1-cent difference (e.g. 1 * 0.75 - 10% -> 0.68,
                    // allowance 0.07 vs 0.08, or unit-price rounding 100 * 1.05 - 10% -> 95.00), omit Percent/BaseAmount
                    // so both R040/R041 and R120 stay strictly valid.
                    $expectedFromPercent = round($rabattBasis * ($rabattProzent / 100.0), 2);
                    $rabattProzentAusweisen = (abs($rabattBetrag - $expectedFromPercent) < 0.005);
                }
            }

            // BT-146: When BG-27/BG-28 AllowanceCharge is emitted, PriceAmount MUST be the un-discounted unit price
            // so PEPPOL-EN16931-R120 holds: LineExtensionAmount == Quantity * PriceAmount - Allowance + Charge.
            // When no AllowanceCharge is emitted (e.g. preisberechnung=3 rounded 100 * 0.01 - 5% -> 1.00 so diff == 0.00),
            // ensure PriceAmount reproduces lineNetAmount (prefer netPriceUnitRounded, else rawPriceRounded, else derived unit price).
            if ($rabattAusweisen) {
                $xmlPriceAmount = $rawPriceRounded;
            } else {
                $xmlPriceAmount = $netPriceUnitRounded;
                if ($menge > 0.0 && abs(round($menge * $xmlPriceAmount, 2) - $lineNetAmount) >= 0.005) {
                    if (abs(round($menge * $rawPriceRounded, 2) - $lineNetAmount) < 0.005) {
                        $xmlPriceAmount = $rawPriceRounded;
                    } else {
                        $derivedUnitPrice = round($lineNetAmount / $menge, 4);
                        if ($derivedUnitPrice >= 0.0 && abs(round($menge * $derivedUnitPrice, 2) - $lineNetAmount) < 0.005) {
                            $xmlPriceAmount = $derivedUnitPrice;
                        }
                    }
                }
            }

            // Line gross amount (informative)
            $lineTaxAmount = round($lineNetAmount * ($steuersatz / 100.0), 2);
            $lineGrossAmount = round($lineNetAmount + $lineTaxAmount, 2);

            $pos['steuersatz'] = $steuersatz;
            $pos['steuertext'] = $steuertext;
            $pos['steuer_kategorie'] = $taxCategory;
            $pos['erloes'] = $erloes ?: ($pos['erloese'] ?? '');
            $pos['unit_code'] = $this->determineUnitCode((string)($pos['einheit'] ?? ''));
            $pos['umsatz_netto_einzeln'] = $netPriceUnitRounded;
            $pos['xml_price_amount'] = $xmlPriceAmount;
            $pos['rabatt_ausweisen'] = $rabattAusweisen;
            $pos['rabatt_prozent_ausweisen'] = $rabattProzentAusweisen;
            $pos['rabatt_ist_zuschlag'] = $rabattIstZuschlag;
            $pos['rabatt_prozent'] = $rabattProzent;
            $pos['rabatt_basis'] = $rabattBasis;
            $pos['rabatt_betrag'] = $rabattBetrag;
            $pos['umsatz_netto_gesamt'] = $lineNetAmount;
            $pos['umsatz_brutto_gesamt'] = $lineGrossAmount;
            $pos['steuerbetrag'] = $lineTaxAmount;

            $processedPositions[$index] = $pos;

            if ($isOptional) {
                $optionalNetto += $lineNetAmount;
                $optionalSteuer += $lineTaxAmount;
                continue;
            }

            if ($isExcluded) {
                continue;
            }

            $lineExtensionAmount += $lineNetAmount;

            // Group net amounts by tax rate & category for EN 16931 category-level tax computation
            $taxGroupKey = sprintf('%s_%.2f', $taxCategory, $steuersatz);
            if (!isset($taxGroups[$taxGroupKey])) {
                $taxGroups[$taxGroupKey] = [
                    'prozent' => $steuersatz,
                    'steuersatz' => $steuersatz,
                    'kategorie' => $taxCategory,
                    'steuertext' => $steuertext,
                    'umsatz_netto' => 0.0,
                    'steuer_betrag' => 0.0,
                    'umsatz_brutto' => 0.0,
                ];
            }
            $taxGroups[$taxGroupKey]['umsatz_netto'] += $lineNetAmount;
        }

        // EN 16931: Calculate tax amount per category on the aggregated taxable basis (BT-116 -> BT-117)
        $taxTotalAmount = 0.0;
        $taxMapByRate = [];
        foreach ($taxGroups as $key => $group) {
            $taxableBasis = round($group['umsatz_netto'], 2);
            $catTaxAmount = round($taxableBasis * ($group['prozent'] / 100.0), 2);
            $catGrossAmount = round($taxableBasis + $catTaxAmount, 2);

            $taxGroups[$key]['umsatz_netto'] = $taxableBasis;
            $taxGroups[$key]['steuer_betrag'] = $catTaxAmount;
            $taxGroups[$key]['umsatz_brutto'] = $catGrossAmount;
            $taxGroups[$key]['steuersatz'] = $group['prozent'];

            $taxTotalAmount += $catTaxAmount;

            $rateKey = (string)(float)$group['prozent'];
            if (!isset($taxMapByRate[$rateKey])) {
                $taxMapByRate[$rateKey] = 0.0;
            }
            $taxMapByRate[$rateKey] = round($taxMapByRate[$rateKey] + $catTaxAmount, 2);
        }

        $lineExtensionAmount = round($lineExtensionAmount, 2);
        $taxExclusiveAmount = $lineExtensionAmount; // Can adjust for document-level allowances/charges if added
        $taxTotalAmount = round($taxTotalAmount, 2);
        $taxInclusiveAmount = round($taxExclusiveAmount + $taxTotalAmount, 2);

        $payableRoundingAmount = 0.0;
        $prepaidAmount = (float)($kopf['angezahlt'] ?? 0.0);
        $payableAmount = round($taxInclusiveAmount - $prepaidAmount + $payableRoundingAmount, 2);

        $summen = [
            'line_extension_amount' => $lineExtensionAmount,
            'tax_basis_total_amount' => $taxExclusiveAmount,
            'tax_exclusive_amount' => $taxExclusiveAmount,
            'tax_total_amount' => $taxTotalAmount,
            'tax_inclusive_amount' => $taxInclusiveAmount,
            'payable_rounding_amount' => $payableRoundingAmount,
            'prepaid_amount' => $prepaidAmount,
            'payable_amount' => $payableAmount,

            'optional_netto' => round($optionalNetto, 2),
            'optional_steuer' => round($optionalSteuer, 2),
            'optional' => round($optionalNetto + $optionalSteuer, 2),

            // German labels
            'netto_gesamt' => $taxExclusiveAmount,
            'steuer_gesamt' => $taxTotalAmount,
            'brutto_gesamt' => $taxInclusiveAmount,
            'zahlbetrag' => $payableAmount,
        ];

        return [
            'positionen' => $processedPositions,
            'steuern' => array_values($taxGroups),
            'summen' => $summen,
            'summen_nach_steuersatz' => $taxMapByRate,
            'umsatz_brutto_gesamt' => $taxInclusiveAmount,
            'steuer_gesamt' => $taxTotalAmount,
            'umsatz_netto_gesamt' => $taxExclusiveAmount,
            'rabatt_vorhanden' => $rabattused
        ];
    }

    /**
     * Determine EN 16931 tax category code (UNCL5305).
     *
     * Standard categories:
     * - S: Standard / reduced rate (> 0%)
     * - Z: Zero rated goods (0%)
     * - E: Exempt from tax
     * - AE: VAT Reverse charge
     * - K: Intra-community supply
     * - G: Export outside the EU
     */
    protected function determineTaxCategory(float $rate, array $pos, array $kopf, bool $taxExempt): string
    {
        if ($taxExempt) {
            $ustBefreit = (int)($kopf['ust_befreit'] ?? ($pos['ust_befreit'] ?? 0));
            if ($ustBefreit === 1 && !empty($kopf['ustid'])) {
                return 'K'; // Intra-community supply (requires buyer VAT ID)
            }
            if ($ustBefreit === 2) {
                return 'G'; // Export outside the EU
            }
            if ($ustBefreit === 3) {
                return 'AE'; // VAT reverse charge
            }
            return 'E'; // Exempt from VAT
        }

        $posTaxType = strtolower(trim($pos['umsatzsteuer'] ?? ''));
        if ($posTaxType === 'befreit') {
            return 'E';
        }

        if ($rate > 0.0) {
            return 'S';
        }

        return 'Z';
    }

    /**
     * Map OpenXE line unit (einheit) to UN/ECE Recommendation 20 unit code.
     *
     * @param string $einheit
     * @return string
     */
    public function determineUnitCode(string $einheit): string
    {
        $e = strtolower(trim($einheit));
        switch ($e) {
            case 'std':
            case 'stunde':
            case 'stunden':
            case 'h':
            case 'hour':
            case 'hours':
            case 'hur':
                return 'HUR';
            case 'tag':
            case 'tage':
            case 'day':
            case 'days':
                return 'DAY';
            case 'woche':
            case 'wochen':
            case 'week':
            case 'weeks':
            case 'wee':
                return 'WEE';
            case 'monat':
            case 'monate':
            case 'month':
            case 'months':
            case 'mon':
                return 'MON';
            case 'jahr':
            case 'jahre':
            case 'year':
            case 'years':
            case 'ann':
                return 'ANN';
            case 'kg':
            case 'kilogramm':
            case 'kilo':
            case 'kgm':
                return 'KGM';
            case 'g':
            case 'gramm':
            case 'grm':
                return 'GRM';
            case 't':
            case 'tonne':
            case 'tonnen':
            case 'tne':
                return 'TNE';
            case 'm':
            case 'meter':
            case 'lfm':
            case 'mtr':
                return 'MTR';
            case 'mm':
            case 'millimeter':
            case 'mmt':
                return 'MMT';
            case 'cm':
            case 'zentimeter':
            case 'centimeter':
            case 'cmt':
                return 'CMT';
            case 'km':
            case 'kilometer':
            case 'kmt':
                return 'KMT';
            case 'qm':
            case 'm2':
            case 'quadratmeter':
            case 'mtk':
                return 'MTK';
            case 'cbm':
            case 'm3':
            case 'kubikmeter':
            case 'mtq':
                return 'MTQ';
            case 'l':
            case 'liter':
            case 'ltr':
                return 'LTR';
            case 'ml':
            case 'milliliter':
            case 'mlt':
                return 'MLT';
            case 'pauschal':
            case 'pauschale':
            case 'psch':
            case 'psch.':
            case 'pau':
            case 'job':
            case 'xpp':
                return 'XPP';
            case 'ls':
                return 'LS';
            case 'set':
            case 'satz':
                return 'SET';
            case 'paket':
            case 'pack':
            case 'packung':
            case 'pkg':
            case 'xpk':
                return 'XPK';
            case 'flasche':
            case 'flaschen':
            case 'bo':
                return 'BO';
            case 'xbo':
                return 'XBO';
            case 'karton':
            case 'kiste':
            case 'box':
            case 'bx':
                return 'BX';
            case 'xbx':
                return 'XBX';
            case 'palette':
            case 'pal':
            case 'px':
                return 'PX';
            case 'xpx':
                return 'XPX';
            case 'h87':
                return 'H87';
            case 'e48':
                return 'E48';
            case 'ea':
                return 'EA';
            case 'nar':
                return 'NAR';
            case 'stk':
            case 'stck':
            case 'stück':
            case 'stueck':
            case 'stk.':
            case 'piece':
            case 'pieces':
            case 'pcs':
            case 'c62':
            default:
                return 'C62';
        }
    }

    /**
     * Prepare calculated document data specifically for electronic invoice XML output (EN 16931 / XRechnung).
     *
     * - Filters out zero-amount positions hidden on the PDF (`ausblenden_im_pdf` and BOM sub-items
     *   under articles with `keineeinzelartikelanzeigen`, recursively), while preserving hidden positions
     *   that carry a non-zero net amount (BR-CO-10, BR-S-08) and keeping at least one line (BR-16).
     * - Prunes orphaned zero-amount tax breakdown groups that no longer match any visible line (BR-S-08).
     * - Trims whitespace-only strings including non-breaking spaces (U+00A0 from `&nbsp;`) on optional
     *   text fields so no empty XML elements are emitted (PEPPOL-EN16931-R008).
     *
     * @param array $belegData
     * @return array
     */
    public function prepareElectronicInvoiceData(array $belegData): array
    {
        // 1. Filter excluded/optional and hidden zero-amount positions (matching totals & PDF visibility)
        if (!empty($belegData['positionen']) && is_array($belegData['positionen'])) {
            $positions = $belegData['positionen'];
            $visiblePositions = [];
            $hiddenArticleIds = [];
            $hideSubItemsMap = [];

            // Pre-populate hideSubItemsMap from already-loaded position columns
            $missingParentIds = [];
            foreach ($positions as $pos) {
                $artikelId = (int)($pos['artikel'] ?? 0);
                if ($artikelId > 0 && array_key_exists('keineeinzelartikelanzeigen', $pos)) {
                    $hideSubItemsMap[$artikelId] = !empty($pos['keineeinzelartikelanzeigen']);
                }
            }
            foreach ($positions as $pos) {
                $parentArtikel = (int)($pos['explodiert_parent_artikel'] ?? 0);
                if ($parentArtikel > 0 && !array_key_exists($parentArtikel, $hideSubItemsMap)) {
                    $missingParentIds[$parentArtikel] = $parentArtikel;
                }
            }

            // Batch-load any missing parent article flags in one query to avoid N+1 queries
            if (!empty($missingParentIds) && isset($this->app->DB)) {
                if (method_exists($this->app->DB, 'SelectArr')) {
                    $idList = implode(',', $missingParentIds);
                    $rows = $this->app->DB->SelectArr(
                        "SELECT id, keineeinzelartikelanzeigen FROM artikel WHERE id IN ({$idList})"
                    ) ?: [];
                    foreach ($rows as $row) {
                        $hideSubItemsMap[(int)$row['id']] = !empty($row['keineeinzelartikelanzeigen']);
                    }
                } elseif (method_exists($this->app->DB, 'Select')) {
                    foreach ($missingParentIds as $pid) {
                        $hideSubItemsMap[$pid] = (bool)$this->app->DB->Select(
                            "SELECT keineeinzelartikelanzeigen FROM artikel WHERE id = {$pid} LIMIT 1"
                        );
                    }
                }
                foreach ($missingParentIds as $pid) {
                    if (!array_key_exists($pid, $hideSubItemsMap)) {
                        $hideSubItemsMap[$pid] = false;
                    }
                }
            }

            $nonExcludedPositions = [];
            foreach ($positions as $pos) {
                // Positions excluded from document totals in calculateDocument() must NEVER appear as InvoiceLines (BR-CO-10),
                // even if no other positions remain (BR-16 will then reject the empty invoice during validation).
                if (!empty($pos['optional']) || !empty($pos['nicht_einrechnen'])) {
                    continue;
                }
                $nonExcludedPositions[] = $pos;

                $hide = false;
                $parentArtikel = (int)($pos['explodiert_parent_artikel'] ?? 0);
                if ($parentArtikel > 0) {
                    $hide = !empty($hideSubItemsMap[$parentArtikel]) || in_array($parentArtikel, $hiddenArticleIds, true);
                    if ($hide) {
                        $artikelId = (int)($pos['artikel'] ?? 0);
                        if ($artikelId > 0) {
                            $hiddenArticleIds[] = $artikelId;
                        }
                    }
                }

                if (!empty($pos['ausblenden_im_pdf'])) {
                    $hide = true;
                }

                $lineNet = round((float)($pos['umsatz_netto_gesamt'] ?? 0.0), 2);
                if (!$hide || $lineNet != 0.0) {
                    $visiblePositions[] = $pos;
                }
            }

            // Always drop optional/nicht_einrechnen lines; fall back to non-excluded lines only if all were hidden 0-EUR sub-items
            $belegData['positionen'] = !empty($visiblePositions)
                ? array_values($visiblePositions)
                : array_values($nonExcludedPositions);
        }

        // 2. Prune orphaned 0.00 tax groups that no longer match any visible position (BR-S-08)
        if (!empty($belegData['steuern']) && is_array($belegData['steuern']) && !empty($belegData['positionen'])) {
            $activeTaxKeys = [];
            foreach ($belegData['positionen'] as $pos) {
                $cat = (string)($pos['steuer_kategorie'] ?? 'S');
                $rate = (float)($pos['steuersatz'] ?? 0.0);
                $activeTaxKeys[sprintf('%s_%.2f', $cat, $rate)] = true;
            }

            $filteredTaxes = [];
            foreach ($belegData['steuern'] as $taxGroup) {
                $cat = (string)($taxGroup['kategorie'] ?? 'S');
                $rate = (float)($taxGroup['prozent'] ?? 0.0);
                $key = sprintf('%s_%.2f', $cat, $rate);
                $net = round((float)($taxGroup['umsatz_netto'] ?? 0.0), 2);
                $tax = round((float)($taxGroup['steuer_betrag'] ?? 0.0), 2);
                if (isset($activeTaxKeys[$key]) || $net != 0.0 || $tax != 0.0) {
                    $filteredTaxes[] = $taxGroup;
                }
            }

            if (!empty($filteredTaxes)) {
                $belegData['steuern'] = array_values($filteredTaxes);
            }
        }

        // 3. Trim whitespace-only text fields including U+00A0 (&nbsp;) to prevent empty XML nodes (PEPPOL-EN16931-R008)
        if (!empty($belegData['positionen']) && is_array($belegData['positionen'])) {
            foreach ($belegData['positionen'] as $key => $pos) {
                foreach (['beschreibung', 'bezeichnung', 'nummer', 'ean'] as $field) {
                    if (isset($pos[$field])) {
                        $belegData['positionen'][$key][$field] = $this->trimUnicodeWhitespace((string)$pos[$field]);
                    }
                }
            }
        }

        if (!empty($belegData['kopf']) && is_array($belegData['kopf'])) {
            foreach ([
                'name', 'strasse', 'ort', 'plz', 'land',
                'kopftext', 'freitext', 'ansprechpartner',
                'kundennummer', 'leitwegid', 'gln', 'email', 'ustid',
                'ihrebestellnummer', 'internet_bestellnummer',
            ] as $field) {
                if (isset($belegData['kopf'][$field])) {
                    $belegData['kopf'][$field] = $this->trimUnicodeWhitespace((string)$belegData['kopf'][$field]);
                }
            }
            if (isset($belegData['kopf']['zahlungsweise']) && is_array($belegData['kopf']['zahlungsweise'])) {
                foreach (['code', 'text'] as $zField) {
                    if (isset($belegData['kopf']['zahlungsweise'][$zField])) {
                        $belegData['kopf']['zahlungsweise'][$zField] = $this->trimUnicodeWhitespace((string)$belegData['kopf']['zahlungsweise'][$zField]);
                    }
                }
                if (isset($belegData['kopf']['zahlungsweise']['konto']) && is_array($belegData['kopf']['zahlungsweise']['konto'])) {
                    foreach (['id', 'name', 'institut'] as $kField) {
                        if (isset($belegData['kopf']['zahlungsweise']['konto'][$kField])) {
                            $belegData['kopf']['zahlungsweise']['konto'][$kField] = $this->trimUnicodeWhitespace((string)$belegData['kopf']['zahlungsweise']['konto'][$kField]);
                        }
                    }
                }
            }
        }

        if (!empty($belegData['rechnungssteller']) && is_array($belegData['rechnungssteller'])) {
            foreach ([
                'name', 'strasse', 'ort', 'plz', 'land',
                'emailadresseempfang', 'telefon', 'steuernummer', 'ustid',
                'handelsregister', 'amtsgericht', 'kontaktperson', 'gln', 'leitwegid',
            ] as $field) {
                if (isset($belegData['rechnungssteller'][$field])) {
                    $belegData['rechnungssteller'][$field] = $this->trimUnicodeWhitespace((string)$belegData['rechnungssteller'][$field]);
                }
            }
        }

        if (!empty($belegData['adresse']) && is_array($belegData['adresse'])) {
            foreach (['kundennummer', 'leitwegid', 'gln', 'email', 'ustid', 'lieferantennummerbeikunde'] as $field) {
                if (isset($belegData['adresse'][$field])) {
                    $belegData['adresse'][$field] = $this->trimUnicodeWhitespace((string)$belegData['adresse'][$field]);
                }
            }
        }

        return $belegData;
    }

    /**
     * Determine whether an UNTDID 4461 payment means code represents a credit transfer requiring a payment account (BR-61).
     *
     * Uses the central zahlungsweisen code registry when available, falling back to the standard EN 16931
     * credit transfer codes (30, 42, 58) when the module is not loaded.
     *
     * @param string $paymentCode
     * @param array|null $untdidCodes Optional pre-fetched UNTDID4461 map
     * @return bool
     */
    protected function isCreditTransferPaymentCode(string $paymentCode, ?array $untdidCodes = null): bool
    {
        if ($paymentCode === '') {
            return false;
        }
        if ($untdidCodes === null) {
            $untdidCodes = (isset($this->app->erp) && method_exists($this->app->erp, 'getZahlungsweisenUNTDID4461codes'))
                ? $this->app->erp->getZahlungsweisenUNTDID4461codes()
                : [];
        }
        if (!empty($untdidCodes)) {
            if (isset($untdidCodes[$paymentCode]['type'])) {
                return $untdidCodes[$paymentCode]['type'] === PaymentMethodData::PaymentMethodClassCreditTransfer;
            }
            if (ctype_digit($paymentCode) && isset($untdidCodes[(int)$paymentCode]['type'])) {
                return $untdidCodes[(int)$paymentCode]['type'] === PaymentMethodData::PaymentMethodClassCreditTransfer;
            }
            return false;
        }
        return in_array($paymentCode, ['30', '42', '58'], true);
    }

    /**
     * Trim ASCII whitespace as well as Unicode non-breaking spaces (U+00A0).
     *
     * @param string $value
     * @return string
     */
    protected function trimUnicodeWhitespace(string $value): string
    {
        $trimmed = preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $value);
        return ($trimmed === null) ? trim($value) : $trimmed;
    }

    /**
     * Validate that mandatory fields for electronic invoicing (EN 16931 / XRechnung) are present.
     *
     * @param array $belegData
     * @return array List of validation error messages (empty if valid)
     */
    public function validateElectronicInvoiceData(array $belegData): array
    {
        $errors = [];
        $kopf = $belegData['kopf'] ?? [];
        $rechnungssteller = $belegData['rechnungssteller'] ?? [];

        if ($this->trimUnicodeWhitespace((string)($rechnungssteller['name'] ?? '')) === '') {
            $errors[] = 'Name des Rechnungsstellers fehlt.';
        }
        if ($this->trimUnicodeWhitespace((string)($rechnungssteller['land'] ?? '')) === '') {
            $errors[] = 'Land des Rechnungsstellers fehlt.';
        }
        if ($this->trimUnicodeWhitespace((string)($rechnungssteller['emailadresseempfang'] ?? '')) === '') {
            $errors[] = 'Zentrale E-Mail des Rechnungsstellers fehlt (PEPPOL-EN16931-R020).';
        }
        if ($this->trimUnicodeWhitespace((string)($kopf['name'] ?? '')) === '') {
            $errors[] = 'Name des Rechnungsempfaengers fehlt.';
        }
        if ($this->trimUnicodeWhitespace((string)($kopf['strasse'] ?? '')) === '') {
            $errors[] = 'Strasse des Rechnungsempfaengers fehlt.';
        }
        if ($this->trimUnicodeWhitespace((string)($kopf['ort'] ?? '')) === '') {
            $errors[] = 'Ort des Rechnungsempfaengers fehlt.';
        }
        if ($this->trimUnicodeWhitespace((string)($kopf['plz'] ?? '')) === '') {
            $errors[] = 'PLZ des Rechnungsempfaengers fehlt.';
        }
        if ($this->trimUnicodeWhitespace((string)($kopf['land'] ?? '')) === '') {
            $errors[] = 'Land des Rechnungsempfaengers fehlt.';
        }

        // EN 16931 BR-16: An invoice must contain at least one invoice line
        if (array_key_exists('positionen', $belegData) && (!is_array($belegData['positionen']) || empty($belegData['positionen']))) {
            $errors[] = 'Rechnung enthaelt keine abrechenbaren Positionen (BR-16).';
        } elseif (!empty($belegData['positionen']) && is_array($belegData['positionen'])) {
            // PEPPOL-EN16931-R120: Verify every XML line satisfies
            // LineExtensionAmount == round(InvoicedQuantity * PriceAmount, 2) - Allowance + Charge
            foreach (array_values($belegData['positionen']) as $idx => $pos) {
                if (!is_array($pos) || !array_key_exists('umsatz_netto_gesamt', $pos)) {
                    continue;
                }
                $qty = (float)($pos['menge'] ?? 0.0);
                $price = isset($pos['xml_price_amount'])
                    ? (float)$pos['xml_price_amount']
                    : (float)($pos['umsatz_netto_einzeln'] ?? ($pos['preis'] ?? 0.0));
                $lineNet = round((float)$pos['umsatz_netto_gesamt'], 2);
                $expected = round($qty * $price, 2);
                if (!empty($pos['rabatt_ausweisen'])) {
                    $acAmount = round((float)($pos['rabatt_betrag'] ?? 0.0), 2);
                    $expected = !empty($pos['rabatt_ist_zuschlag'])
                        ? round($expected + $acAmount, 2)
                        : round($expected - $acAmount, 2);
                }
                if (abs($expected - $lineNet) >= 0.005) {
                    $posLabel = $this->trimUnicodeWhitespace((string)($pos['bezeichnung'] ?? ''));
                    $errors[] = sprintf(
                        'Position %d%s: Zeilennetto (%.2f) stimmt nicht mit Menge x Einzelpreis%s (%.2f) ueberein (PEPPOL-EN16931-R120).',
                        $idx + 1,
                        $posLabel !== '' ? (' (' . $posLabel . ')') : '',
                        $lineNet,
                        !empty($pos['rabatt_ausweisen']) ? ' +/- Rabatt/Zuschlag' : '',
                        $expected
                    );
                }
            }
        }

        // Payment means validation (EN 16931 BR-49 / BR-61)
        $zahlungsweise = is_array($kopf['zahlungsweise'] ?? null) ? $kopf['zahlungsweise'] : [];
        $paymentCode = $this->trimUnicodeWhitespace((string)($zahlungsweise['code'] ?? ''));
        if ($paymentCode === '') {
            $errors[] = 'Zahlungsart-Code (UNTDID4461 / BT-81) der Zahlungsweise fehlt (BR-49).';
        } elseif ($this->isCreditTransferPaymentCode($paymentCode)) {
            $accountId = $this->trimUnicodeWhitespace((string)($zahlungsweise['konto']['id'] ?? ''));
            if ($accountId === '') {
                $errors[] = 'Zahlungskonto / IBAN (BT-84) fuer Ueberweisungs-Zahlungsweise fehlt (BR-61).';
            }
        }

        return $errors;
    }

    /**
     * Collect standard company / seller data.
     */
    protected function getCompanyData(): array
    {
        $erp = $this->app->erp ?? null;
        if (!$erp) {
            return [];
        }

        return [
            'name' => (string)$erp->Firmendaten('name'),
            'strasse' => (string)$erp->Firmendaten('strasse'),
            'ort' => (string)$erp->Firmendaten('ort'),
            'plz' => (string)$erp->Firmendaten('plz'),
            'land' => (string)($erp->Firmendaten('land') ?: 'DE'),
            'steuernummer' => (string)$erp->Firmendaten('steuernummer'),
            'ustid' => (string)$erp->Firmendaten('ustid'),
            'bank' => (string)$erp->Firmendaten('bank'),
            'iban' => (string)$erp->Firmendaten('iban'),
            'bic' => (string)$erp->Firmendaten('swift'),
            'emailadresseempfang' => (string)$erp->Firmendaten('emailadresseempfang'),
            'telefon' => (string)$erp->Firmendaten('telefon'),
            'telefax' => (string)$erp->Firmendaten('telefax'),
            'handelsregister' => (string)$erp->Firmendaten('handelsregister'),
            'amtsgericht' => (string)$erp->Firmendaten('amtsgericht'),
            'gln' => (string)$erp->Firmendaten('gln'),
            'leitwegid' => (string)$erp->Firmendaten('leitwegid'),
            'glaeubigeridentnr' => (string)$erp->Firmendaten('glaeubigeridentnr'),
        ];
    }
}
