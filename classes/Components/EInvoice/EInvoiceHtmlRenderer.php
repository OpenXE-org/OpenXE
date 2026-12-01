<?php

namespace Xentral\Components\EInvoice;

/**
 * Renders parsed invoice data as a self-contained, safely escaped HTML preview.
 */
class EInvoiceHtmlRenderer
{
    public function renderHtml(array $parsedInvoice, array $options = []): string
    {
        $escape = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $doc = (array)($parsedInvoice['document'] ?? []);
        $seller = (array)($parsedInvoice['seller'] ?? []);
        $buyer = (array)($parsedInvoice['buyer'] ?? []);
        $totals = (array)($parsedInvoice['totals'] ?? []);
        $skonto = (array)($parsedInvoice['skonto'] ?? []);
        $format = (string)($parsedInvoice['format'] ?? '');
        $badge = $format === 'zugferd_pdf' ? 'ZUGFeRD / Factur-X' : ($format === 'cii' ? 'ZUGFeRD / Factur-X' : 'XRechnung / UBL');

        $downloadUrl = '';
        if (isset($options['download_url']) && is_string($options['download_url'])) {
            $candidate = trim($options['download_url']);
            if (preg_match('~^(?:https?://[^\s<>"\']+|/(?!/)[^\s<>"\']*|\./[^\s<>"\']*|\.\./[^\s<>"\']*)$~i', $candidate)) {
                $downloadUrl = $candidate;
            }
        }

        $partyCard = static function (string $title, array $party, bool $seller) use ($escape): string {
            $fields = [
                'Straße' => $party['street'] ?? '',
                'PLZ / Ort' => trim((string)($party['zip'] ?? '') . ' ' . (string)($party['city'] ?? '')),
                'Land' => $party['country'] ?? '',
                'USt-IdNr.' => $party['vat_id'] ?? '',
            ];
            if ($seller) {
                $fields['Steuernummer'] = $party['tax_number'] ?? '';
                $fields['E-Mail'] = $party['email'] ?? '';
                $fields['Telefon'] = $party['phone'] ?? '';
            } else {
                $fields['Kundennummer'] = $party['customer_number'] ?? '';
            }
            $html = '<section class="card"><h2>' . $escape($title) . '</h2><strong>' . $escape($party['name'] ?? '') . '</strong><dl>';
            foreach ($fields as $label => $value) {
                if ((string)$value !== '') {
                    $html .= '<dt>' . $escape($label) . '</dt><dd>' . $escape($value) . '</dd>';
                }
            }
            return $html . '</dl></section>';
        };

        $html = '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>Elektronische Rechnung</title><style>'
            . '*,*::before,*::after{box-sizing:border-box}body{margin:0;padding:24px;background:#f3f5f8;color:#1f2937;font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}'
            . '.invoice{max-width:1100px;margin:auto;background:#fff;border-radius:12px;padding:clamp(18px,4vw,36px);box-shadow:0 4px 24px #17203312}'
            . 'header{display:flex;justify-content:space-between;gap:20px;align-items:flex-start;border-bottom:1px solid #e5e7eb;padding-bottom:22px;margin-bottom:24px}'
            . 'h1{font-size:clamp(23px,3vw,32px);margin:0 0 6px}h2{font-size:17px;margin:0 0 12px}.muted{color:#64748b;font-size:13px}.badge{display:inline-block;background:#e8f1ff;color:#174ea6;border-radius:20px;padding:4px 12px;font-weight:650;font-size:13px}'
            . '.cards{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;margin:22px 0}.card{border:1px solid #e5e7eb;border-radius:9px;padding:16px;min-width:0}dl{display:grid;grid-template-columns:minmax(90px,auto) 1fr;gap:3px 12px;margin:12px 0 0;font-size:14px}dt{color:#64748b}dd{margin:0;overflow-wrap:anywhere}'
            . '.meta{margin-top:16px;display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:9px 20px}.meta div{overflow-wrap:anywhere}.section{margin-top:28px}table{width:100%;border-collapse:collapse;font-size:14px}th,td{text-align:left;padding:10px 8px;border-bottom:1px solid #e5e7eb}th{background:#f8fafc;color:#475569;font-size:12px;text-transform:uppercase}td.num,th.num{text-align:right;white-space:nowrap}.scroll{overflow-x:auto}.payment-totals{display:grid;grid-template-columns:1fr minmax(230px,380px);gap:24px;margin-top:24px}.totals{margin-left:auto;width:100%;max-width:380px}.totals div{display:flex;justify-content:space-between;padding:6px 0}.totals .due{border-top:2px solid #334155;margin-top:6px;padding-top:12px;font-size:18px;font-weight:700}.button{display:inline-block;margin-top:12px;padding:8px 13px;border-radius:6px;background:#175cd3;color:white;text-decoration:none;font-weight:600}.checksum{word-break:break-all}.empty{color:#64748b}@media(max-width:680px){body{padding:10px}.cards,.payment-totals{grid-template-columns:1fr}header{display:block}.totals{max-width:none}th,td{padding:8px 5px}}'
            . '</style></head><body><main class="invoice"><header><div><h1>Rechnung ' . $escape($doc['invoice_number'] ?? '') . '</h1>'
            . '<div>' . $escape($doc['issue_date'] ?? '') . ($doc['due_date'] ?? '' ? ' · Fällig: ' . $escape($doc['due_date']) : '') . '</div>'
            . '<div class="meta"><div><span class="muted">Referenz</span><br>' . $escape($doc['buyer_reference'] ?? '') . '</div><div><span class="muted">Bestellung</span><br>' . $escape($doc['order_reference'] ?? '') . '</div></div></div>'
            . '<div><span class="badge">' . $escape($badge) . '</span><div class="muted checksum" style="margin-top:12px">SHA-256 · ' . $escape($parsedInvoice['sha256'] ?? '') . '</div>'
            . ($downloadUrl !== '' ? '<a class="button" href="' . $escape($downloadUrl) . '" download>Original-XML herunterladen</a>' : '') . '</div></header>'
            . '<div class="cards">' . $partyCard('Verkäufer', $seller, true) . $partyCard('Käufer', $buyer, false) . '</div>';

        $html .= '<section class="section"><h2>Positionen</h2><div class="scroll"><table><thead><tr><th>Pos.</th><th>Bezeichnung</th><th class="num">Menge</th><th>Einheit</th><th class="num">Einzelpreis</th><th class="num">USt.</th><th class="num">Netto</th></tr></thead><tbody>';
        foreach ((array)($parsedInvoice['lines'] ?? []) as $line) {
            $name = trim((string)($line['name'] ?? '') . ((string)($line['description'] ?? '') !== '' ? ' — ' . (string)$line['description'] : ''));
            $html .= '<tr><td>' . $escape($line['id'] ?? '') . '</td><td>' . $escape($name) . '</td><td class="num">' . $escape($line['quantity'] ?? '') . '</td><td>' . $escape($line['unit_code'] ?? '') . '</td><td class="num">' . $escape($line['unit_price'] ?? '') . '</td><td class="num">' . $escape($line['tax_rate'] ?? '') . '%</td><td class="num">' . $escape($line['line_net_amount'] ?? '') . '</td></tr>';
        }
        if (empty($parsedInvoice['lines'])) {
            $html .= '<tr><td colspan="7" class="empty">Keine Positionen vorhanden.</td></tr>';
        }
        $html .= '</tbody></table></div></section><div class="payment-totals"><section class="section"><h2>Zahlungsdaten</h2><dl>';
        foreach (['IBAN' => $seller['iban'] ?? '', 'BIC' => $seller['bic'] ?? '', 'Kontoinhaber' => $seller['account_name'] ?? '', 'Skonto' => !empty($skonto['percent']) ? $skonto['percent'] . '% in ' . ($skonto['days'] ?? 0) . ' Tagen' : ''] as $label => $value) {
            if ((string)$value !== '') {
                $html .= '<dt>' . $escape($label) . '</dt><dd>' . $escape($value) . '</dd>';
            }
        }
        if (!empty($doc['payment_terms'])) {
            $html .= '<dt>Zahlungsbedingung</dt><dd>' . $escape($doc['payment_terms']) . '</dd>';
        }
        $html .= '</dl></section><section class="section"><h2>Summen</h2><div class="totals">';
        $totalLabels = [
            'line_extension_amount' => 'Nettosumme',
            'tax_exclusive_amount' => 'Steuerpflichtiger Betrag',
            'tax_total_amount' => 'Umsatzsteuer',
            'tax_inclusive_amount' => 'Bruttosumme',
            'prepaid_amount' => 'Bereits bezahlt',
        ];
        foreach ($totalLabels as $key => $label) {
            if (isset($totals[$key]) && (float)$totals[$key] !== 0.0) {
                $html .= '<div><span>' . $escape($label) . '</span><strong>' . $escape($totals[$key]) . ' ' . $escape($doc['currency'] ?? '') . '</strong></div>';
            }
        }
        $payableDisplay = array_key_exists('payable_amount', $totals) && $totals['payable_amount'] !== null
            ? $escape($totals['payable_amount']) . ' ' . $escape($doc['currency'] ?? '')
            : '—';
        $html .= '<div class="due"><span>Zu zahlen</span><strong>' . $payableDisplay . '</strong></div></div></section></div>';

        $html .= '<section class="section"><h2>Steueraufschlüsselung</h2><div class="scroll"><table><thead><tr><th>Kategorie</th><th class="num">Steuersatz</th><th class="num">Bemessungsgrundlage</th><th class="num">Steuerbetrag</th><th>Befreiungsgrund</th></tr></thead><tbody>';
        foreach ((array)($parsedInvoice['tax_breakdown'] ?? []) as $tax) {
            $html .= '<tr><td>' . $escape($tax['category'] ?? '') . '</td><td class="num">' . $escape($tax['rate'] ?? '') . '%</td><td class="num">' . $escape($tax['taxable_amount'] ?? '') . '</td><td class="num">' . $escape($tax['tax_amount'] ?? '') . '</td><td>' . $escape($tax['exemption_reason'] ?? '') . '</td></tr>';
        }
        if (empty($parsedInvoice['tax_breakdown'])) {
            $html .= '<tr><td colspan="5" class="empty">Keine Steueraufschlüsselung vorhanden.</td></tr>';
        }
        return $html . '</tbody></table></div></section></main></body></html>';
    }
}
