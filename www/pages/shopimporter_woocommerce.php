<?php
/*
 **** COPYRIGHT & LICENSE NOTICE *** DO NOT REMOVE ****
 *
 * Xentral (c) Xentral ERP Sorftware GmbH, Fuggerstrasse 11, D-86150 Augsburg, * Germany 2019
 *
 * This file is licensed under the Embedded Projects General Public License *Version 3.1.
 *
 * You should have received a copy of this license from your vendor and/or *along with this file; If not, please visit www.wawision.de/Lizenzhinweis
 * to obtain the text of the corresponding license version.
 *
 **** END OF COPYRIGHT & LICENSE NOTICE *** DO NOT REMOVE ****
 */
?>
<?php
use Xentral\Components\Http\JsonResponse;
use Xentral\Modules\Onlineshop\Data\ArticleExportResult;
use Xentral\Modules\Onlineshop\Data\OrderStatus;
use Xentral\Modules\Onlineshop\Data\OrderStatusUpdateRequest;
use Xentral\Components\Logger\Logger;

class Shopimporter_Woocommerce extends ShopimporterBase
{
  // protected $canexport = false;

  public $intern = false;
  public $shopid;
  public $data;

  const TIMEOUT = 30;

  /**
   * @var $client WCClient $client
   */
  public WCClient $client;
  public $url;

  /** These variables hold the status strings WooCommerce is using to represent
   * the order status. They can easily be adjusted by the user via the GUI.
   */
  public $statusPending;
  public $statusProcessing;
  public $statusCompleted;
  public $priceType;

  /**
   * Stores the preferences that the user can change when editing this shop importer
   * TODO: Looks like this should be moved to ShopimporterBase
   * Unlike the other shop importers this is stored as an object variable - we dont
   * want every single function that needs some prefrences to init a new SQL query
   * @var $preferences array
   */
  protected $preferences;

  private $protokoll;
  /**
   * @var Application
   */
  protected $app;
  protected $dump;

  /*
   * Variables for wordpress API
   */
  private $ImportWordpressUserName;
  private $ImportWordpressApplicationPassword;
  private $wordpress_api_path = "wp-json/wp/v2/";
  private $dateienuebertragen;

/** @var Logger $logger */
  public $logger;

  public $backorders_array = array("no","notify","yes");

  /** @var bool $ssl_ignore Whether to ignore SSL certificate validation */
  public $ssl_ignore;

  /** @var string $lastImportTimestamp ISO-8601 UTC timestamp of the last successful import */
  public $lastImportTimestamp;

  /** @var bool $lastImportTimestampIsFallback True when lastImportTimestamp was computed as 30-day fallback */
  public $lastImportTimestampIsFallback = false;

  /** @var int[] $lastImportOrderIds WooCommerce order IDs within the current timestamp bucket */
  public $lastImportOrderIds = [];

  public function __construct($app, $intern = false)
  {
    $this->app = $app;
    $this->intern = true;
    $this->logger = $app->Container->get('Logger');
  }

  public function ImportList()
  {
    $msg = $this->app->erp->base64_url_encode('<div class="info">Sie k&ouml;nnen hier die Shops einstellen</div>');
    header('Location: index.php?module=onlineshops&action=list&msg=' . $msg);
    exit;
  }

  /**
   * Returns the total number of orders pending import since the last import
   * timestamp. Uses the WC v3 after= parameter and reads the count from
   * the X-WP-Total response header (per_page=1 to minimise payload).
   *
   * @return int
   */
  public function ImportGetAuftraegeAnzahl()
  {
    $this->migrateAbNummerIfNeeded();

    $configuredStatuses = array_map('trim', explode(';', (string) $this->statusPending));

    if (!empty($this->lastImportOrderIds)) {
      $cursorTs = strtotime($this->lastImportTimestamp);
      if ($cursorTs === false) {
        $this->logger->error('WooCommerce ImportGetAuftraegeAnzahl: invalid lastImportTimestamp cursor', ['cursor' => $this->lastImportTimestamp]);
        return 0;
      }
      $afterTs = gmdate('Y-m-d\TH:i:s', max(0, $cursorTs - 1));
      $queryArgs = [
        'status'   => $configuredStatuses,
        'after'    => $afterTs,
        'per_page' => 1,
        'exclude'  => array_values($this->lastImportOrderIds),
      ];
    } else {
      $queryArgs = [
        'status'   => $configuredStatuses,
        'after'    => $this->lastImportTimestamp,
        'per_page' => 1,
      ];
    }

    try {
      $this->client->get('orders', $queryArgs);
    } catch (Exception $e) {
      $this->logger->warning('WooCommerce ImportGetAuftraegeAnzahl: API request failed: ' . $e->getMessage());
      return 0;
    }

    $wcResponse = $this->client->getLastResponse();
    if ($wcResponse === null) {
      $this->logger->warning('WooCommerce ImportGetAuftraegeAnzahl: getLastResponse() returned null');
      return 0;
    }

    $total = $wcResponse->getHeader('x-wp-total');
    if ($total === null) {
      $this->logger->warning('WooCommerce ImportGetAuftraegeAnzahl: X-WP-Total header missing');
      return 0;
    }

    return (int) $total;
  }

  /**
   * Queries the WooCommerce API for the oldest pending order since the last
   * import timestamp and returns it as a Xentral-formatted array with at most
   * one element. The caller (shopimport.php::RemoteGetAuftrag loop) expects
   * $result[0] per iteration; this contract must be maintained.
   *
   * The after-filter advances per order so each caller-iteration fetches the
   * next order. A crash between RemoteGetAuftrag() and the shopimport_auftraege
   * INSERT loses at most this one order (consistent with pre-#262 behaviour).
   *
   * @return array Array with at most one order entry, or empty array if none.
   */
  public function ImportGetAuftrag()
  {
    $data = $this->CatchRemoteCommand('data');

    $this->migrateAbNummerIfNeeded();

    $configuredStatuses = array_map('trim', explode(';', (string) $this->statusPending));

    if (!empty($this->lastImportOrderIds)) {
      $cursorTs = strtotime($this->lastImportTimestamp);
      if ($cursorTs === false) {
        $this->logger->error('WooCommerce ImportGetAuftrag: invalid lastImportTimestamp cursor', ['cursor' => $this->lastImportTimestamp]);
        return null;
      }
      $afterTs = gmdate('Y-m-d\TH:i:s', max(0, $cursorTs - 1));
      $queryArgs = [
        'status'   => $configuredStatuses,
        'after'    => $afterTs,
        'per_page' => 1,
        'page'     => 1,
        'orderby'  => 'date',
        'order'    => 'asc',
        'exclude'  => array_values($this->lastImportOrderIds),
      ];
    } else {
      $queryArgs = [
        'status'   => $configuredStatuses,
        'after'    => $this->lastImportTimestamp,
        'per_page' => 1,
        'page'     => 1,
        'orderby'  => 'date',
        'order'    => 'asc',
      ];
    }

    try {
      $pageOrders = $this->client->get('orders', $queryArgs);
    } catch (Exception $e) {
      $this->logger->warning('WooCommerce ImportGetAuftrag: ' . $e->getMessage());
      return null;
    }

    if (empty($pageOrders)) {
      return null;
    }

    if (!is_array($pageOrders)) {
      $this->logger->warning('WooCommerce ImportGetAuftrag: unexpected orders response type');
      return null;
    }

    $wcOrder = $pageOrders[0] ?? null;
    if ($wcOrder === null) {
      return null;
    }

    $order = $this->parseOrder($wcOrder);

    // Persist tuple cursor so the next Caller-iteration advances past this order.
    // Using ts-1s in the query means same-second peers are still fetched, while
    // the exclude=[id] parameter prevents re-delivering this exact order.
    if (!empty($wcOrder->date_created_gmt) && !empty($wcOrder->id)) {
      $this->persistLastImportCursor((string) $wcOrder->date_created_gmt, (int) $wcOrder->id);
    }

    return [[
      'id'        => $order['auftrag'],
      'sessionid' => '',
      'logdatei'  => '',
      'warenkorb' => base64_encode(serialize($order)),
    ]];
  }

  /**
   * Resolves a legacy WooCommerce order ID (ab_nummer) to the order's
   * date_created_gmt timestamp for the one-shot transition from cursor-
   * based to timestamp-based import.
   *
   * @param int $abNummer WooCommerce order ID
   * @return string|null ISO-8601 UTC timestamp or null on failure
   */
  private function resolveAbNummerToTimestamp($abNummer)
  {
    try {
      $order = $this->client->get('orders/' . $abNummer);
    } catch (Exception $e) {
      $this->logger->warning('WooCommerce resolveAbNummerToTimestamp(' . $abNummer . '): ' . $e->getMessage());
      return null;
    }

    if (empty($order->date_created_gmt)) {
      $this->logger->warning('WooCommerce resolveAbNummerToTimestamp(' . $abNummer . '): date_created_gmt missing');
      return null;
    }

    $ts = strtotime((string) $order->date_created_gmt);
    if ($ts === false) {
      return null;
    }
    return gmdate('Y-m-d\TH:i:s', $ts - 1);
  }

  /**
   * Runs the one-shot legacy ab_nummer -> timestamp migration when the stored
   * cursor is still the 30-day fallback and the caller passes an ab_nummer.
   * Idempotent: once migrated, lastImportTimestampIsFallback flips to false
   * and subsequent calls become no-ops.
   */
  private function migrateAbNummerIfNeeded()
  {
    if (!$this->lastImportTimestampIsFallback) {
      return;
    }
    $data = $this->CatchRemoteCommand('data');
    if (empty($data['ab_nummer'])) {
      return;
    }
    $resolved = $this->resolveAbNummerToTimestamp((int) $data['ab_nummer']);
    if ($resolved !== null) {
      $this->persistLastImportTimestamp($resolved);
      return;
    }
    // Resolution failed (order deleted, 404, missing date_created_gmt). Persist the
    // current 30-day fallback so subsequent runs use a stable lower bound
    // instead of sliding the window on every cron cycle.
    $this->logger->warning(
      sprintf(
        'WooCommerce ab_nummer=%d konnte nicht aufgeloest werden; persistiere 30-Tage-Fallback als Cursor',
        (int) $data['ab_nummer']
      )
    );
    $this->persistLastImportTimestamp($this->lastImportTimestamp);
  }

  // This function searches the wcOrder for the specified WC Meta key
  // and returns it if found, null otherise
  public function get_wc_meta($wcOrder, $meta_key)
  {
    $value = null;
    foreach ($wcOrder->meta_data as $meta) {
      if ($meta->key == $meta_key) {
        $value = $meta->value;
        break;
      }
    }
    return $value;
  }

  // Parse the given WooCommerce order, return a Xentral array-represented order.
  // Overload this method whenever additional attributes are required.
  public function parseOrder($wcOrder)
  {


    $order = array();
    $order['auftragsdaten'] = $wcOrder;

    $isBillingCompany = !self::emptyString(
      $wcOrder->billing->company
    );

    $isShippingCompany = !self::emptyString(
      $wcOrder->shipping->company
    );

    $seperateShippingAddress = !self::compareObjects(
      $wcOrder->billing,
      $wcOrder->shipping,
      [
        'first_name',
        'second_name',
        'company',
        'address_1',
        'address_2',
        'city',
        'state',
        'postcode',
        'country'
      ]
    );

    if ($isBillingCompany) {
      $order['name'] = $wcOrder->billing->company;
      $order['anrede'] = 'firma';
      $order['ansprechpartner'] = $wcOrder->billing->first_name . ' ' . $wcOrder->billing->last_name;
    } else {
      $order['name'] = $wcOrder->billing->first_name . ' ' . $wcOrder->billing->last_name;

      // Retrieve title from meta data
      // This is not a standard WC Feature! Should work with the very popuplar "WooCommerce germanized" plugin though
      $meta_title = $this->get_wc_meta($wcOrder, "_billing_title");
      if (!is_null($meta_title)) {
        $order['anrede'] = ($meta_title == 'mrs') ? 'frau' : 'herr';
      }
    }

    if (!empty($wcOrder->subshop)) {
      $order['subshop'] = $wcOrder->subshop;
    }

    // General order properties and billing address
    $order['auftrag'] = $wcOrder->id;
    $order['order'] = json_decode(json_encode($wcOrder), true);
    $order['strasse'] = $wcOrder->billing->address_1;
    if (!empty($wcOrder->billing->address_2)) {
      $order['adresszusatz'] = $wcOrder->billing->address_2;
    }
    $order['plz'] = $wcOrder->billing->postcode;
    $order['ort'] = $wcOrder->billing->city;
    $order['land'] = $wcOrder->billing->country;
    $order['email'] = $wcOrder->billing->email;
    $order['telefon'] = $wcOrder->billing->phone;
    $order['bestelldatum'] = $wcOrder->date_created;
    $order['gesamtsumme'] = $wcOrder->total;
    $order['transaktionsnummer'] = $wcOrder->transaction_id;
    $order['onlinebestellnummer'] = $wcOrder->number;
    $order['versandkostenbrutto'] = $wcOrder->shipping_total + $wcOrder->shipping_tax;
    $order['internebemerkung'] = $wcOrder->customer_note;

    if (!empty((string) $wcOrder->currency)) {
      $warenkorb['waehrung'] = (string) $wcOrder->currency;
    }
    //

    //
    // Coupon Codes
    //
    $discount_total = (float) $wcOrder->discount_total;
    $discount_tax = (float) $wcOrder->discount_tax;

    if ($discount_total != 0) { // Discount was applied to this order

      // Calculate coupon amount
      if ($discount_tax == 0) {
        // Tax calculations are not enabled for any used coupon
        $order['rabattnetto'] = -abs((float) $discount_total);
      } else {
        // At least one used coupon has tax calculations enabled
        $order['rabattbrutto'] = -abs((float) $discount_total);
        $order['rabattbrutto'] += -abs((float) $discount_tax);
      }

      // Set coupon name
      $couponLine = $wcOrder->coupon_lines;

      // Check if we have a valid coupon line just to be sure and set the coupon name
      if ($couponLine && is_array($couponLine) && isset($couponLine[0]) && (String) $couponLine[0]->code !== '') {
        $order['rabattname'] = (String) $couponLine[0]->code;
      }
    }

    $seperateShippingAddress = !self::compareObjects(
      $wcOrder->billing,
      $wcOrder->shipping,
      [
        'first_name',
        'second_name',
        'company',
        'address_1',
        'address_2',
        'city',
        'state',
        'postcode',
        'country'
      ]
    );

    if ($seperateShippingAddress) {
      $order['abweichendelieferadresse'] = '1';

      if ($isShippingCompany) {
        $order['lieferadresse_name'] = $wcOrder->shipping->company;
        $order['lieferadresse_ansprechpartner'] = $wcOrder->shipping->first_name . ' ' . $wcOrder->shipping->last_name;
      } else {
        $order['lieferadresse_name'] = $wcOrder->shipping->first_name . ' ' . $wcOrder->shipping->last_name;
      }

      $order['lieferadresse_strasse'] = $wcOrder->shipping->address_1;
      if (!empty($wcOrder->shipping->address_2)) {
        $order['lieferadresse_adresszusatz'] = $wcOrder->shipping->address_2;
      }
      $order['lieferadresse_plz'] = $wcOrder->shipping->postcode;
      $order['lieferadresse_ort'] = $wcOrder->shipping->city;
      $order['lieferadresse_land'] = $wcOrder->shipping->country;
    }

    // VAT stuff

    $vatId = $this->get_wc_meta($wcOrder, "_billing_ustid");
    if (!is_null($vatId) && !self::emptyString($vatId)) {
      $order['ustid'] = $vatId;
    }

    foreach ($wcOrder->line_items as $wcOrderItem) {
      $order['articlelist'][] = $this->parseItem($wcOrderItem);
    }

    $order['zahlungsweise'] = $wcOrder->payment_method;
    $order['lieferung'] = $wcOrder->shipping_lines[0]->method_id;

    return $order;
  }

  function parseItem($wcOrderItem)
  {
    // The WC API doesnt expose the net price of a single product in the get order endpoint.
    // We could query each individual product and get the price, but that would result in a
    // huge amount of HTTP requests.
    //
    // We could use the price_netto attribute in the order item, but we get a higher precision using
    // this custom calculation as we have access to the exact `total_tax` amount.
    // Passing the net value of the line eliminates rounding issues if the position happens to have large quantites

    switch ($this->priceType) {
      case 'grosscalculated':
        $priceValue = ((float) $wcOrderItem->subtotal + (float) $wcOrderItem->subtotal_tax) / (float) $wcOrderItem->quantity;
        $priceType = 'price';
        break;
      case 'netcalculated':
      default:
        $priceType = 'price_netto';
        $priceValue = (float) $wcOrderItem->subtotal / (float) $wcOrderItem->quantity;
        break;
    }

    $orderItem = array();
    $orderItem['articleid'] = $wcOrderItem->sku;
    $orderItem['name'] = $wcOrderItem->name;
    $orderItem[$priceType] = $priceValue;
    $orderItem['quantity'] = $wcOrderItem->quantity;

    // The item could be a variable product in which case we have to retrieve the sku of the variation product
    if (!empty($wcOrderItem->variation_id)) {
      $variation_product_sku = $this->getSKUByShopId($wcOrderItem->product_id, $wcOrderItem->variation_id);
      if (!empty($variation_product_sku)) {
        $orderItem['articleid'] = $variation_product_sku;
      }
    }

    return $orderItem;
  }

  /**
   * Sets the Order status to processing, meaning we've successfully imported
   * the order into our DB. This prevents the order from beeing imported again.
   */
  public function ImportDeleteAuftrag()
  {
    $orderId = $this->CatchRemoteCommand('data')['auftrag'];

    if (!empty($orderId)) {
      $this->client->put('orders/' . $orderId, [
        'status' => $this->statusProcessing,
      ]);
    }

    return 'ok';
  }

  /**
   * Updates the order status once payment and shipping are set to ok.
   * Also updates the order with the shipping tracking code
   * @return string
   * @throws WCHttpClientException
   */
  public function ImportUpdateAuftrag()
  {
    /** @var OrderStatusUpdateRequest $data */
    $data = $this->CatchRemoteCommand('data');

    if ($data->orderStatus !== OrderStatus::Completed)
      return;

    if (isset($data->shipments)) {
      $trackingCode = $data->shipments[0]?->trackingNumber;
    }

    if (!empty($trackingCode)) {
      $this->client->post('orders/' . $data->shopOrderId . '/notes', [
        'note' => 'Tracking Code: ' . $trackingCode
      ]);

      $this->logger->info(
        "WooCommerce Tracking Code Rückmeldung für Auftrag: " . $data->orderId,
        [
          'orderId' => $data->shopOrderId,
          'trackingCode' => $trackingCode
        ]
      );
    }

    $updateData = [
      'status' => $this->statusCompleted,
      'meta_data' => [
        [
          'key' => 'tracking_code',
          'value' => $trackingCode
        ],
        [
          'key' => 'shipping_carrier',
          'value' => $data->shipments[0]?->shippingMethod
        ]
      ],
    ];
    $this->client->put('orders/' . $data->shopOrderId, $updateData);

    $this->logger->info(
      "WooCommerce Statusrückmeldung 'completed' für Auftrag: " . $data->orderId,
      [
        'orderId' => $data->shopOrderId,
        'status' => $this->statusCompleted
      ]
    );
    return 'ok';
  }

  /**
   * This function syncs the current stock to the remote WooCommerce shop.
   * Uses WC REST v3 batch endpoints to reduce HTTP round-trips from 2n to
   * roughly ceil(n/100) + ceil(n/100) requests.
   *
   * @return int Number of articles successfully synced
   * @throws WCHttpClientException
   */
  public function ImportSendListLager()
  {
    $tmp = $this->CatchRemoteCommand('data');
    $anzahl = 0;
    $ctmp = (!empty($tmp) ? count($tmp) : 0);
    $this->logger->debug("WooCommerce ImportSendListLager ".$ctmp." entries");

    // --- Step 1: Collect all SKUs and compute desired stock params ---

    // $pendingUpdates: sku => ['lageranzahl' => int, 'status' => string]
    $pendingUpdates = [];

    for ($i = 0; $i < $ctmp; $i++) {
      $artikel = $tmp[$i]['artikel'];
      if ($artikel === 'ignore') {
        continue;
      }
      $nummer = $tmp[$i]['nummer'];
      if (!empty($tmp[$i]['artikelnummer_fremdnummern'][0]['nummer'])) {
        $nummer = $tmp[$i]['artikelnummer_fremdnummern'][0]['nummer'];
      }
      $lageranzahl = $tmp[$i]['anzahl_lager'];
      $pseudolager = trim($tmp[$i]['pseudolager']);
      $inaktiv = $tmp[$i]['inaktiv'];
      $status = 'publish';

      if ($pseudolager !== '') {
        $lageranzahl = $pseudolager;
      }
      if ($tmp[$i]['ausverkauft']) {
        $lageranzahl = 0;
      }
      if ($inaktiv) {
        $status = 'private';
      }

      $pendingUpdates[$nummer] = [
        'lageranzahl' => $lageranzahl,
        'status' => $status,
      ];
    }

    if (empty($pendingUpdates)) {
      return 0;
    }

    // --- Step 2: Bulk-resolve SKUs to WC product IDs ---
    // WC REST v3 accepts a comma-separated list in the ?sku= parameter.
    // We fetch in chunks of 100 to stay within per_page limits.

    // $skuMap: sku => ['id' => int, 'parent' => int, 'isvariant' => bool]
    $skuMap = [];
    $skuChunks = array_chunk(array_keys($pendingUpdates), 100);

    foreach ($skuChunks as $skuChunk) {
      $skuCsv = implode(',', $skuChunk);
      try {
        $products = $this->client->get('products', [
          'sku' => $skuCsv,
          'per_page' => 100,
        ]);
      } catch (Exception $e) {
        $this->logger->error(
          'WooCommerce SKU-Lookup-Chunk fehlgeschlagen: ' . $e->getMessage(),
          ['chunk_size' => count($skuChunk)]
        );
        continue;
      }
      if (!is_array($products)) {
        continue;
      }
      foreach ($products as $product) {
        if (!isset($product->sku)) {
          continue;
        }
        $skuMap[$product->sku] = [
          'id' => $product->id,
          'parent' => $product->parent_id ?? 0,
          'isvariant' => !empty($product->parent_id),
        ];
      }
    }

    // --- Step 3: Split into simple products and variations ---
    // simpleItems: list of batch-update items for POST products/batch
    // variationItems: parent_id => list of batch-update items for POST products/{parent}/variations/batch

    $simpleItems = [];
    $variationItems = [];

    foreach ($pendingUpdates as $sku => $params) {
      if (!isset($skuMap[$sku])) {
        $this->logger->error(
          "WooCommerce Artikel $sku wurde im Online-Shop nicht gefunden! Falsche Artikelnummer im Shop hinterlegt?"
        );
        continue;
      }

      $info = $skuMap[$sku];
      $item = [
        'id' => $info['id'],
        'manage_stock' => true,
        'stock_quantity' => $params['lageranzahl'],
        'status' => $params['status'],
      ];

      if ($info['isvariant']) {
        $variationItems[$info['parent']][] = $item;
      } else {
        $simpleItems[] = $item;
      }
    }

    // --- Step 4: Send batch updates in chunks of 100, handle partial errors ---

    // Simple products
    foreach (array_chunk($simpleItems, 100) as $chunk) {
      try {
        $response = $this->client->post('products/batch', ['update' => $chunk]);
        $anzahl += $this->processBatchResponse($response, 'products/batch');
      } catch (Exception $e) {
        $this->logger->error('WooCommerce Batch-Request fehlgeschlagen fuer products/batch: ' . $e->getMessage());
      }
    }

    // Variations (one batch endpoint per parent product)
    foreach ($variationItems as $parentId => $items) {
      foreach (array_chunk($items, 100) as $chunk) {
        $endpoint = 'products/' . $parentId . '/variations/batch';
        try {
          $response = $this->client->post($endpoint, ['update' => $chunk]);
          $anzahl += $this->processBatchResponse($response, $endpoint);
        } catch (Exception $e) {
          $this->logger->error('WooCommerce Batch-Request fehlgeschlagen fuer ' . $endpoint . ': ' . $e->getMessage());
        }
      }
    }

    return $anzahl;
  }

  /**
   * Evaluates a WC batch response object, logs per-item errors, and returns
   * the count of successfully updated items.
   *
   * @param object $response Decoded JSON response from the batch endpoint.
   * @param string $endpoint Endpoint label used in log messages.
   * @return int Number of items reported as updated without error.
   */
  private function processBatchResponse($response, $endpoint)
  {
    $successCount = 0;

    if (!is_object($response) && !is_array($response)) {
      $this->logger->error("WooCommerce Batch-Response ungueltig fuer $endpoint");
      return 0;
    }

    // Normalise object and array responses to a single array shape so that
    // the is_array() branch above is actually evaluated instead of silently
    // reporting zero updates.
    $payload = is_object($response) ? (array) $response : $response;

    // Successful updates are in response->update
    $updated = $payload['update'] ?? [];
    if (!is_iterable($updated)) {
      $updated = [];
    }
    foreach ($updated as $item) {
      $itemId = $item->id ?? '?';
      // WC embeds per-item errors inside the update array when an item fails
      if (isset($item->error)) {
        $code = $item->error->code ?? '';
        $message = $item->error->message ?? '';
        $this->logger->error(
          "WooCommerce Batch-Fehler ($endpoint) fuer ID {$itemId}: [$code] $message"
        );
      } else {
        $this->logger->info(
          "WooCommerce Lagerzahlenuebertragung (Batch) fuer Artikel-ID {$itemId} erfolgreich",
          ['endpoint' => $endpoint]
        );
        $successCount++;
      }
    }

    // Top-level errors array (some WC versions use this)
    $errors = $payload['errors'] ?? [];
    if (!is_iterable($errors)) {
      $errors = [];
    }
    foreach ($errors as $err) {
      $code = $err->code ?? '';
      $message = $err->message ?? '';
      $this->logger->error(
        "WooCommerce Batch-Fehler ($endpoint): [$code] $message"
      );
    }

    return $successCount;
  }

  public function ImportStorniereAuftrag()
  {
    $orderId = $this->CatchRemoteCommand('data')['auftrag'];
    if (!empty($orderId)) {
      $this->client->put('orders/' . $orderId, [
        'status' => 'cancelled',
      ]);
    } else {
      return 'failed';
    }
    return 'ok';
  }

  public function ImportSendList()
  {
    $tmp = $this->catchRemoteCommand('data');
    $anzahl = 0;
    $return = [];
    $ctmp = (!empty($tmp) ? count($tmp) : 0);
    $this->logger->debug("WooCommerce ImportSendList ".$ctmp." entries");

    // Prepare files
    $alle_dateien = array(); // pfad, dateiname
    if ($this->dateienuebertragen) {
        for ($i = 0; $i < $ctmp; $i++) {
            $dateien_artikel = array();
            if (isset($tmp[$i]['Dateien'])) {
                // apply naming
                foreach ($tmp[$i]['Dateien'] as $key => $datei) {
                    if (!empty($this->filenamesmarty)) {
                        $smarty = new Smarty;
                        $directory = $this->app->erp->GetTMP().'/smarty/templates';
                        $smarty->setCompileDir($directory);
                        $dateidata = $datei;
                        $dateidata['dateiname'] = pathinfo($dateidata['filename'] , PATHINFO_FILENAME);
                        $dateidata['endung'] = pathinfo($dateidata['filename'], PATHINFO_EXTENSION);
                        $dateidata['artikel'] = (object) $datei['artikeldata'];
                        $smarty->assign('artikel', (object) $tmp[$i]);
                        $smarty->assign('datei', (object) $dateidata);
                        $transformed = $smarty->fetch('string:'.$this->filenamesmarty);
                        if (!empty($transformed)) {
                            $basename = pathinfo($transformed, PATHINFO_FILENAME);
                            $ext = pathinfo($transformed, PATHINFO_EXTENSION);
                            if (empty($ext)) {
                                $ext = $datei['dateiendung'];
                            }
                            $datei['filename'] = $basename.".".$ext;
                        }
                    }
                    // Ensure unique names
                    if (in_array($datei['filename'],array_column($dateien_artikel,'filename'))) {
                        $filecount = 0;
                        $base = pathinfo($datei['filename'], PATHINFO_FILENAME);
                        $extension = pathinfo($datei['filename'], PATHINFO_EXTENSION);
                        do {
                            $filecount++;
                            $filename = $base.$this->fileunique.$filecount.'.'.$extension;
                        } while (in_array($filename,array_column($dateien_artikel,'filename')));
                        $datei['filename'] = $filename;
                    }
                    unset($datei['artikeldata']);
                    $dateien_artikel[] = $datei;
                }
                $alle_dateien = array_merge($alle_dateien,$dateien_artikel);
            }
        } // Artikel loop files

        // Each filename only once
        $unique_filename = array_unique(array_column($alle_dateien, 'filename'));
        $alle_dateien = array_intersect_key($alle_dateien, $unique_filename);
        $this->logger->debug("WooCommerce ImportSendList ".count($alle_dateien)." files", $alle_dateien);

        // Upload all the files and save wordpress id
        $uploaded_files = $this->uploadFiles($alle_dateien);
        if ($uploaded_files['success']) {
            $this->logger->debug("WooCommerce ImportSendList uploaded " .count($uploaded_files['files'])." files", $uploaded_files);
        } else {
            $this->logger->error("WooCommerce ImportSendList failed", $uploaded_files);
            throw new Exception("WooCommerce ImportSendList upload failed"); // For now, better to fail only the affected articles
        }
    }
    // Files

    for ($i = 0; $i < $ctmp; $i++) {
      $return[$i] = new ArticleExportResult();
      $return[$i]->success = true;
      $artikel = $tmp[$i]['artikel'];

      $this->logger->debug("WooCommerce ImportSendList start artikel ".$tmp[$i]['nummer'], $tmp[$i]);

      if ($artikel === 'ignore') {
        continue;
      }

        if (!empty($this->productsmarty)) {
            $smarty = new Smarty;
            $directory = $this->app->erp->GetTMP().'/smarty/templates';
            $smarty->setCompileDir($directory);
            $smarty->assign('artikel', (object) $tmp[$i]);
            $smarty_array = json_decode($this->productsmarty, true);
            if (empty($smarty_array)) {
                throw new Exception("Article smarty template JSON decode error! ".print_r(json_last_error_msg(),true));
            }
            $transformed = json_decode($smarty->fetch('string:'.$this->productsmarty),true);
            $tmp[$i] = array_merge((array) $tmp[$i], $transformed);

            $this->logger->debug("WooCommerce Productsmarty angewendet", $tmp[$i]);
        }

      $return[$i]->articleId = intval($artikel);
      $nummer = $tmp[$i]['nummer'];
      if (!empty($tmp[$i]['artikelnummer_fremdnummern'][0]['nummer'])) {
        $nummer = $tmp[$i]['artikelnummer_fremdnummern'][0]['nummer'];
      }
      $laststock = $tmp[$i]['restmenge'];
      $inaktiv = $tmp[$i]['inaktiv'];
      $shippingtime = $tmp[$i]['lieferzeitmanuell'];

      $hersteller = $tmp[$i]['hersteller'];
      $herstellerlink = $tmp[$i]['herstellerlink'];

      $name_de = html_entity_decode($tmp[$i]['name_de']);
      $name_en = html_entity_decode($tmp[$i]['name_en']);

//        print_r($tmp[$i]); exit();

      $description = html_entity_decode($tmp[$i]['uebersicht_de']);
      $description_en = html_entity_decode($tmp[$i]['uebersicht_en']);
      $preis = $tmp[$i]['preis'];

      $kurzbeschreibung = $tmp[$i]['kurztext_de'];

      $weight_kg = $tmp[$i]['gewicht'];
      $dim_length = $tmp[$i]['laenge'];
      $dim_width = $tmp[$i]['breite'];
      $dim_height = $tmp[$i]['hoehe'];

      // Sanitize dimensions
      if (self::emptyString($weight_kg))
        $weight_kg = null;

      if (self::emptyString($dim_length))
        $dim_length = null;

      if (self::emptyString($dim_width))
        $dim_width = null;

      if (self::emptyString($dim_height))
        $dim_height = null;

      $pseudopreis = $tmp[$i]['pseudopreis'];// *1.19;
      if ($pseudopreis <= $preis)
        $pseudopreis = $preis;
      $steuersatz = $tmp[$i]['steuersatz'];
      if ($steuersatz > 1.10) {
        $steuersatz = 'normal';
      } else {
        $steuersatz = 'ermaessigt';
      }

      $lageranzahl = $tmp[$i]['anzahl_lager'];
      $pseudolager = trim($tmp[$i]['pseudolager']);

      if ($pseudolager > 0)
        $lageranzahl = $pseudolager;
      if ($tmp[$i]['ausverkauft'] == "1") {
        $lageranzahl = 0;
        $laststock = "1";
      }

      if ($inaktiv)
        $aktiv = 0;
      else
        $aktiv = 1;

      $product_id = 0;
      if ($laststock != "1")
        $laststock = 0;

      $remoteIdInformation = $this->getShopIdBySKU($nummer);
      $product_id = $remoteIdInformation['id'] ?? null;
      $parent_id = $remoteIdInformation['parent'] ?? null;
      $isVariant = $remoteIdInformation['isvariant'] ?? false;

      $commonMetaData = array();

        if (!empty($this->metadatasmarty)) {
            $smarty = new Smarty;
            $directory = $this->app->erp->GetTMP().'/smarty/templates';
            $smarty->setCompileDir($directory);
            $smarty->assign('artikel', (object) $tmp[$i]);
            $smarty_array = json_decode($this->metadatasmarty, true);
            if (empty($smarty_array)) {
                throw new Exception("Metadata smarty template JSON decode error! ".print_r(json_last_error_msg(),true));
            }
            $transformed = json_decode($smarty->fetch('string:'.$this->metadatasmarty),true);
            foreach ($transformed as $key => $value) {
                $commonMetaData[] = array('key' => $key, 'value' => $value);
            }
            $this->logger->debug("WooCommerce Metadatasmarty angewendet", $commonMetaData);
        }

      // Attributes that are used for both updating an existing product as well as creating a new one
      $commonProductAtts = [
        'name' => $name_de,
        'description' => $description,
        'status' => ($aktiv ? 'publish' : 'private'),
        'regular_price' => number_format($pseudopreis, 2, '.', ''),
        'sale_price' => number_format($preis, 2, '.', ''),
        'short_description' => $kurzbeschreibung,
        'weight' => $weight_kg,
        'dimensions' => [
          'length' => $dim_length,
          'width' => $dim_width,
          'height' => $dim_height
        ],
        'global_unique_id' => $tmp[$i]['ean'],
        'meta_data' => $commonMetaData,
      ];

      if ($lageranzahl === 0) {
        $commonProductAtts['stock_status'] = 'outofstock';
        $commonProductAtts['manage_stock'] = true;
      } elseif ($lageranzahl === '') {
        $commonProductAtts['stock_status'] = 'instock';
        $commonProductAtts['manage_stock'] = false;
      } else {
        $commonProductAtts['stock_status'] = 'instock';
        $commonProductAtts['manage_stock'] = true;
      }

      $commonProductAtts['backorders'] = $this->backorders_array[$this->backorders];

      if ($lageranzahl !== '') {
        $commonProductAtts['stock_quantity'] = (int) $lageranzahl;
      }

      if (isset($tmp[$i]['Dateien'])) {
        if (!empty($uploaded_files['files'])) {
            $attachments = array();

            foreach ($tmp[$i]['Dateien'] as $datei) {
                // find file in uploaded_files
                $key = array_search($datei['dateipfad'], array_column($uploaded_files['files'], 'dateipfad'));
                if ($key !== false) {
                    $uploaded_file = $uploaded_files['files'][$key];
                    if ($uploaded_file['type'] == 'shopbild') {
                        $commonProductAtts['images'][] = [
                            'id' => $uploaded_file['wordpressid']
                        ];
                    }
                    else if (in_array(strtolower($uploaded_file['type']),$this->dateienuebertragen)) {
                        $attachments[] = array('name' => $uploaded_file['name'], 'wp_media_id' => $uploaded_file['wordpressid'], 'typ' => $uploaded_file['type']);
                    }
                } else {
                    $return[$i]->message .= "Datei wurde nicht exportiert: ".$datei['filename'];
                }
            }

            array_multisort(
                array_column($attachments, 'name'),
                SORT_ASC,
                SORT_NATURAL,
                $attachments
            );

            if (!empty($attachments)) {
                $commonProductAtts['meta_data'][] = array('key' => 'openxe_product_attachments', 'value' => $attachments);
            }
        }
      }

      // TODO: Kategoriebaum wird noch nicht uebertragen

      // if(isset($tmp[$i]['kompletter_kategorienbaum'])){
      //   $baum = $tmp[$i]['kompletter_kategorienbaum'];
      //   $this->updateKategorieBaum($baum);
      // }

      // Update the associated product categories

        $chosenCats = array();
        if (isset($tmp[$i]['kategorien']) || isset($tmp[$i]['kategoriename'])) {
            $kategorien = $tmp[$i]['kategorien'];
            if (!($kategorien) && !self::emptyString($tmp[$i]['kategoriename'])) {
              $kategorien = array(
                array(
                  'name' => $tmp[$i]['kategoriename'],
                )
              );
            }

            if ((!empty($kategorien) ? count($kategorien) : 0) > 0) {

              $this->logger->debug("WooCommerce suche Kategorien: ".implode(", ",array_column($kategorien,'name')));

              // Retrive all WC categories via API
              $allWooCommerceCategories = $this->client->get('products/categories', ['per_page' => '100']);

              $searchWpCategories = [];
              foreach ($allWooCommerceCategories as $a) {
                $searchWpCategories[$a->id] = $a->name;
              }
              // searchWPCategories is an assoc array of type WCCatId(Int) -> WCCatName(string)

              // Iterate over the categories that are choosen in xentral
              foreach ($kategorien as $k => $v) {
                $wawi_cat_name = $v['name'];

                $wcCatId = null;

                // If WC has a matching category. We match based on name!
                if (array_search($wawi_cat_name, array_values($searchWpCategories)) !== false) {
                  // get  id of that WC Category
                  $wcCatId = array_search($wawi_cat_name, $searchWpCategories);

                } else if ($this->kategorienuebertragen) {

                  // No matching category exists
                  $wcCatId = $this->client->post('products/categories', [
                    'name' => $wawi_cat_name,
                  ])->id;

                  $this->logger->debug("WooCommerce Kategorie angelegt: ".$wawi_cat_name);

                } else {
                  $this->logger->error("WooCommerce Kategorie nicht gefunden: ".$wawi_cat_name);
                }

                if ($wcCatId) {
                    $chosenCats[] = array('id' => $wcCatId);
                }
              }
            }
        }

      if (!empty($chosenCats)) {
        $commonProductAtts['categories'] = $chosenCats;
      }

      // Brands
      if (isset($tmp[$i]['marke'])) {
        $allWooCommerceBrands = $this->client->get('products/brands', ['per_page' => '100']);
        foreach ($allWooCommerceBrands as $k => $v) {
            if ($v->name == $tmp[$i]['marke']) {
                $commonProductAtts['brands'] = [['id' => $v->id]];
                break;
            }
        }
        if(empty($commonProductAtts['brands'])) {
            $this->logger->error("WooCommerce Marke nicht gefunden: ".$tmp[$i]['marke']);
        }
      }

      if (!is_null($product_id)) {
        // Product exists - check if it's a variation or regular product
        $this->logger->debug("WooCommerce ImportSendList update product");
        if ($isVariant && !empty($parent_id)) {
          // This is a VARIATION - use the variations endpoint
          // Variations don't support certain attributes (they inherit from parent)
          $variationAtts = [
            'regular_price' => $commonProductAtts['regular_price'],
            'sale_price' => $commonProductAtts['sale_price'],
            'weight' => $commonProductAtts['weight'],
            'dimensions' => $commonProductAtts['dimensions'],
            'stock_status' => $commonProductAtts['stock_status'],
            'manage_stock' => $commonProductAtts['manage_stock'],
          ];
          if (isset($commonProductAtts['stock_quantity'])) {
            $variationAtts['stock_quantity'] = $commonProductAtts['stock_quantity'];
          }
          // Update status: 'publish' for variations is handled differently
          if (!$aktiv) {
            $variationAtts['status'] = 'private';
          }

          $this->client->put('products/' . $parent_id . '/variations/' . $product_id, $variationAtts);

          $this->logger->info("WooCommerce Variante geändert für Artikel: $nummer / Variation: $product_id (Parent: $parent_id), noch ".($ctmp - $i -1 )." Artikel");
        } else {
          // This is a regular product
          $this->client->put('products/' . $product_id, array_merge([

          ], $commonProductAtts));

          $this->logger->info("WooCommerce Artikel geändert für Artikel: $nummer / $product_id, noch ".($ctmp - $i -1 )." Artikel");
        }
      } else {
        // create a new product
        $this->logger->debug("WooCommerce ImportSendList create product");
        $product_id = $this->client->post('products/', array_merge([
          'sku' => $nummer,
        ], $commonProductAtts))->id;
        $this->logger->info("WooCommerce neuer Artikel angelegt: $nummer, noch ".($ctmp - $i - 1)." Artikel");
      }
    }
    return $return;
    // return array($product_id,$anzahl,$nummer,$steuersatz, $preis);
  }

  /**
   * Checks the connection to the WooCommerce API by trying a simple API request
   *
   * @return string
   */
  public function ImportAuth(bool $ssl_ignore = false)
  {
    try {
      $orders = $this->client->get('orders', ['per_page' => '1']);
    } catch (Exception $e) {
      return 'failed: Keine Verbindung zur API - ' . $e->getMessage();
    }

    if (!empty($this->ImportWordpressUserName)) {
        $result = $this->wordpress_request('users/me', ssl_ignore: $this->ssl_ignore, debug: true);
        if ($result['status'] != 1) {
            return 'failed: Verbindung zur Wordpress API '.$result['message'];
        }
    }
    return 'success';
  }

  /**
   * This is called by class.remote.php, initializes some class variables from the DB
   * @param  [type] $shopid [description]
   * @param  [type] $data   [description]
   * @return [type]         [description]
   * @throws WCHttpClientException
   */
  public function getKonfig($shopid, $data)
  {
    $this->shopid = $shopid;
    $this->data = $data;

    $preferences_json = $this->app->DB->Select("SELECT einstellungen_json FROM shopexport WHERE id = '$this->shopid' LIMIT 1");
    $preferences = [];
    if ($preferences_json) {
      $preferences = json_decode($preferences_json, true) ?? [];
    }

    $felder = $preferences['felder'] ?? [];

    $this->protokoll = $felder['protokoll'] ?? null;
    $this->ssl_ignore = $felder['ssl_ignore'] ?? false;
    $this->debug = $felder['debug'] ?? false;
    $ImportWooCommerceApiSecret = $felder['ImportWoocommerceApiSecret'] ?? '';
    $ImportWooCommerceApiKey = $felder['ImportWoocommerceApiKey'] ?? '';
    $ImportWooCommerceApiUrl = $felder['ImportWoocommerceApiUrl'] ?? '';

    $this->ImportWordpressUserName = $felder['ImportWordpressUserName'];
    $this->ImportWordpressApplicationPassword = $felder['ImportWordpressApplicationPassword'];

    $this->filenamesmarty = $felder['filenamesmarty'];
    $this->productsmarty = $felder['productsmarty'];
    $this->metadatasmarty = $felder['metadatasmarty'];
    $this->fileunique = $felder['fileunique'];

    $shopexportArr =  $this->app->DB->SelectRow("SELECT * FROM shopexport WHERE id = '$this->shopid' LIMIT 1");

    $dateienuebertragen = $shopexportArr['dateienuebertragen'];
    $this->kategorienuebertragen = $shopexportArr['kategorienuebertragen'];

    $this->dateienuebertragen = explode(',',str_replace(' ','',strtolower($dateienuebertragen)));

    $this->statusPending = $felder['statusPending'] ?? 'pending';
    $this->statusProcessing = $felder['statusProcessing'] ?? 'processing';
    $this->statusCompleted = $felder['statusCompleted'] ?? 'completed';
    $this->timeout = (int) $felder['timeout'] ?? SELF::TIMEOUT;

    $this->priceType = $felder['priceType'] ?? null;

    $this->backorders = $felder['backorders'];

    $this->url = $ImportWooCommerceApiUrl;
    $this->client = new WCClient(
      //URL des WooCommerce Rest Servers
      $ImportWooCommerceApiUrl,
      //WooCommerce API Key
      $ImportWooCommerceApiKey,
      //WooCommerce API Secret
      $ImportWooCommerceApiSecret,
      ["query_string_auth" => true, 'timeout' => $this->timeout],
      $this->logger,
      $this->ssl_ignore
    );

    $storedTimestamp = $preferences['felder']['letzter_import_timestamp'] ?? null;
    if (!empty($storedTimestamp)) {
      $this->lastImportTimestamp = $storedTimestamp;
      $this->lastImportTimestampIsFallback = false;
    } else {
      $this->lastImportTimestamp = gmdate('Y-m-d\TH:i:s', strtotime('-30 days'));
      $this->lastImportTimestampIsFallback = true;
    }

    $storedIds = $preferences['felder']['letzter_import_order_ids'] ?? null;
    $this->lastImportOrderIds = is_array($storedIds)
      ? array_values(array_filter(array_map('intval', $storedIds)))
      : [];

  }

  /**
   * Backwards-compatible wrapper: persists timestamp only (order id cleared).
   * Use persistLastImportCursor() when both timestamp and order id are available.
   *
   * @param string $isoUtcDate ISO-8601 UTC timestamp, e.g. '2026-04-20T12:34:56'
   * @return void
   */
  public function persistLastImportTimestamp($isoUtcDate)
  {
    $this->persistLastImportCursor($isoUtcDate, null);
  }

  /**
   * Persists the tuple cursor (timestamp + accumulated order-id bucket) to
   * shopexport.einstellungen_json. Does a read-modify-write to preserve all
   * other fields.
   *
   * Bucket logic:
   *  - $orderId === null  → migration path; ids list is cleared.
   *  - same timestamp as stored → append $orderId to the ids list.
   *  - new timestamp → reset ids list to [$orderId].
   *
   * @param string   $isoUtcDate ISO-8601 UTC timestamp, e.g. '2026-04-20T12:34:56'
   * @param int|null $orderId    WooCommerce order ID, or null (migration path)
   * @return void
   */
  public function persistLastImportCursor($isoUtcDate, $orderId = null)
  {
    $shopid = (int)$this->shopid;
    $einstellungen_json = $this->app->DB->Select(
      "SELECT einstellungen_json FROM shopexport WHERE id = '$shopid' LIMIT 1"
    );
    $current = [];
    if (!empty($einstellungen_json)) {
      $current = json_decode($einstellungen_json, true) ?: [];
    }
    if (!isset($current['felder']) || !is_array($current['felder'])) {
      $current['felder'] = [];
    }

    $previousTs  = $current['felder']['letzter_import_timestamp'] ?? null;
    $previousIds = $current['felder']['letzter_import_order_ids'] ?? [];
    if (!is_array($previousIds)) {
      $previousIds = [];
    }

    // Determine ids list for the new state.
    if ($orderId === null) {
      // Migration path — timestamp without a concrete order-id anchor.
      $newIds = [];
    } elseif ($previousTs !== null && $isoUtcDate === $previousTs) {
      // Same timestamp bucket — append id if not already present.
      $newIds = $previousIds;
      if (!in_array((int) $orderId, $newIds, true)) {
        $newIds[] = (int) $orderId;
      }
    } else {
      // New timestamp bucket — reset list to only this id.
      $newIds = [(int) $orderId];
    }

    $current['felder']['letzter_import_timestamp']  = $isoUtcDate;
    $current['felder']['letzter_import_order_ids']  = $newIds;

    $jsonEncoded = $this->app->DB->real_escape_string(json_encode($current));
    $this->app->DB->Update(
      "UPDATE shopexport SET einstellungen_json = '$jsonEncoded' WHERE id = '$shopid'"
    );
    $this->lastImportTimestamp = $isoUtcDate;
    $this->lastImportOrderIds  = $newIds;
  }

  /**
   * @param array $shopArr
   * @param array $postData
   *
   * @return array
   */
  public function updateShopexportArr($shopArr, $postData)
  {
    $shopArr['demomodus'] = 0;
    $shopArr['anzgleichzeitig'] = 1;
    $shopArr['cronjobaktiv'] = 1;

    return $shopArr;
  }

  /**
   * @return JsonResponse|null
   */
  public function AuthByAssistent()
  {
    $ImportWooCommerceApiKey = $this->app->Secure->GetPOST('ImportWoocommerceApiKey');
    $ImportWooCommerceApiSecret = $this->app->Secure->GetPOST('ImportWoocommerceApiSecret');
    $ImportWooCommerceApiUrl = $this->app->Secure->GetPOST('ImportWoocommerceApiUrl');
    $ssl_ignore = $this->app->Secure->GetPOST('ssl_ignore');

    if (empty($ImportWooCommerceApiUrl)) {
      return new JsonResponse(['error' => 'Bitte die API-Url angeben'], JsonResponse::HTTP_BAD_REQUEST);
    }
    if (empty($ImportWooCommerceApiKey)) {
      return new JsonResponse(['error' => 'Bitte den API-Key angeben'], JsonResponse::HTTP_BAD_REQUEST);
    }
    if (empty($ImportWooCommerceApiSecret)) {
      return new JsonResponse(['error' => 'Bitte das API-Secret angeben'], JsonResponse::HTTP_BAD_REQUEST);
    }
    $this->client = new WCClient(
      $ImportWooCommerceApiUrl,
      $ImportWooCommerceApiKey,
      $ImportWooCommerceApiSecret,
      ['query_string_auth' => true],
      $this->logger,
      $ssl_ignore
    );
    $auth = $this->ImportAuth($ssl_ignore);

    if ($auth !== 'success') {
      return new JsonResponse(['error' => $auth], JsonResponse::HTTP_BAD_REQUEST);
    }

    return null;
  }

  /**
   * @return array[]
   */
  public function getCreateForm()
  {
    return [
      [
        'id' => 0,
        'name' => 'urls',
        'inputs' => [
          [
            'label' => 'API Url',
            'type' => 'text',
            'name' => 'ImportWoocommerceApiUrl',
            'validation' => true,
          ],

        ],
      ],
      [
        'id' => 1,
        'name' => 'username',
        'inputs' => [
          [
            'label' => 'API Key',
            'type' => 'text',
            'name' => 'ImportWoocommerceApiKey',
            'validation' => true,
          ],
        ],
      ],
      [
        'id' => 2,
        'name' => 'password',
        'inputs' => [
          [
            'label' => 'API Secret',
            'type' => 'password',
            'name' => 'ImportWoocommerceApiSecret',
            'validation' => true,
          ],
        ],
      ],
    ];
  }

  /**
   * Returns the WooCommerce Product Id of a product given the SKU (= Xentral arikelnummer)
   *
   * @param string $sku Artikelnummer
   *
   * @return array|null The WooCommerce product id of the given product, null if such a product does not exist
   * @throws WCHttpClientException
   */
  private function getShopIdBySKU($sku)
  {
    // Retrieve the product with the given sku.
    // Note: We limit the result set to 1 (per_page=1), so this doesnt work
    // if there are multiple products with the same sku. should not happen in practice anyway
    $product = $this->client->get('products', ['sku' => $sku, 'per_page' => 1]);

    // We look at the first product in the array.
    // We may get an empty array, in that case null is returned
    if (isset($product[0])) {
      return [
        'id' => $product[0]->id,
        'parent' => $product[0]->parent_id,
        'isvariant' => !empty($product[0]->parent_id)
      ];
    }

    return null;
  }

  private function getSKUByShopId($articleid, $variationid)
  {
    $product = $this->client->get("products/$articleid/variations/$variationid");

    // We look at the first product in the array.
    // We may get an empty array, in that case null is returned
    if (!empty($product))
      return $product->sku;
    return null;
  }

  public function EinstellungenStruktur()
  {
    return
      array(
        'ausblenden' => array('abholmodus' => array('zeitbereich')),
        'archiv' => array('ab_nummer'),
        'felder' => array(
        'debug' => array('typ' => 'checkbox', 'bezeichnung' => 'Debugging im Log:'),
        'ssl_ignore' => array('typ' => 'checkbox', 'bezeichnung' => 'SSL-Prüfung abschalten:', 'info' => 'Nur für Testzwecke!'),
        'ImportWoocommerceApiKey' => array('typ' => 'text', 'bezeichnung' => '{|API Key:', 'size' => 60),
        'ImportWoocommerceApiSecret' => array('typ' => 'text', 'bezeichnung' => '{|API Secret|}:', 'size' => 60),
        'ImportWoocommerceApiUrl' => array('typ' => 'text', 'bezeichnung' => '{|API Url|}:', 'size' => 40),
        'ImportWordpressUserName' => array('typ' => 'text', 'bezeichnung' => '{|Wordpress Benutzername:', 'size' => 60, 'info' => 'Für Dateiuploads'),
        'ImportWordpressApplicationPassword' => array('typ' => 'text', 'bezeichnung' => '{|Wordpress Anwendungspasswort:', 'size' => 60, 'info' => 'Für Dateiuploads'),
        'statusPending' => array('typ' => 'text', 'bezeichnung' => '{|Statusname Bestellung offen|}:', 'size' => 40, 'default' => 'pending', 'info' => '({|ggfs. getrennt durch ";": pending;on-hold|})'),
        'statusProcessing' => array('typ' => 'text', 'bezeichnung' => '{|Statusname Bestellung in Bearbeitung|}:', 'size' => 10, 'default' => 'processing'),
        'statusCompleted' => array('typ' => 'text', 'bezeichnung' => '{|Statusname Bestellung fertig|}:', 'size' => 10, 'default' => 'completed'),
        'priceType' => array('typ' => 'select', 'bezeichnung' => '{|Preisberechnungsgrundlage bei Auftragsimport|}', 'optionen' => array('netcalculated' => '{|Nettopreis zurückrechnen (Standard)|}', 'grosscalculated' => '{|Bruttopreis zurückrechnen|}')),
        'timeout' => array('typ' => 'text', 'bezeichnung' => '{|Timeout in Sekunden|}:', 'size' => 40, 'default' => '30', 'info' => ''),
        'backorders' => array('typ' => 'select', 'bezeichnung' => '{|Einstellungen für Backorders|}:', 'optionen' => $this->backorders_array, 'info' => ''),
        'productsmarty' => [
            'typ' => 'textarea',
            'cols' => 80,
            'rows' => 5,
            'bezeichnung' => '{|Artikeldaten Smarty-Template JSON|}:',
            'info' => 'Beispiel:<br>{<br />&nbsp; &nbsp; "name_en": "{$artikel-&gt;hersteller} {$artikel-&gt;name_en}"<br />&nbsp; &nbsp; "marke": "{$artikel-&gt;hersteller}"<br />}',
            'size' => 120,
        ],
        'metadatasmarty' => [
            'typ' => 'textarea',
            'cols' => 80,
            'rows' => 5,
            'bezeichnung' => '{|Metadaten Smarty-Template JSON|}:',
            'info' => 'Beispiel:<br>{<br />&nbsp; &nbsp; "openxe_meta": {<br />&nbsp; &nbsp; &nbsp; &nbsp; "mpn": "{$artikel-&gt;herstellernummer}",<br />&nbsp; &nbsp; &nbsp; &nbsp; "manufacturer": "{$artikel-&gt;hersteller}"<br />&nbsp; &nbsp; }<br />}',
            'size' => 120,
        ],
        'filenamesmarty' => [
            'typ' => 'textarea',
            'cols' => 80,
            'rows' => 5,
            'bezeichnung' => '{|Smarty-Template f&uuml;r Benennung der Dateien|}:',
            'info' => 'Beispiel:{$artikel->hersteller}-{$artikel->herstellernummer}-{$artikel->stichwort}-{$datei->titel}.{$datei->endung}<br>Dateifelder: dateiname, endung, mimetype, titel, beschreibung, id, version, stichwort, extid',
            'size' => 120,
        ],
        'fileunique' => array('typ' => 'text', 'bezeichnung' => '{|Trennzeichen für Mehrfachdateinamen|}:', 'size' => 11, 'default' => '-'),
        'dateienuebertragen' => array('typ' => 'info', 'bezeichnung' => '{|Datei&uuml;bertragung|}', 'info' => 'Dateien werden &uuml;ber Wordpress API hochgeladen und im Produkt in den Metadaten als Array "product_attachments" mit Präfix (s.o.) hinterlegt. Diese k&ouml;nnen dann z.B. mit einem Snippet angezeigt werden. Felder: "typ", "wp_media_id", "name". Der URL kann mit wp_get_attachment_url($wp_media_id) ermittelt werden.'),
        )
      );
  }

  /**
   * Compares two Objects and returns true if every variable in items
   * is the same in $a and $b
   * @param  Obj $a     [description]
   * @param  Obj $b     [description]
   * @param  array $items [description]
   * @return Bool        [description]
   */
  protected static function compareObjects($a, $b, $items)
  {
    foreach ($items as $v) {
      if (property_exists($a, $v) && property_exists($b, $v)) {
        if ($a->$v != $b->$v) {
          //print_r($v);
          return false;
        }
      }
    }
    return true;
  }

  /**
   * Returns true when the string entered is empty, after stripping whitespace
   * @param  String $string input
   * @return String         output
   */
  protected static function emptyString($string)
  {
    return (strlen(trim($string)) == 0);
  }

  function wordpress_request(string $endpoint, $postdata = null, $method = null, $getdata = null, string $content_disposition = null, string $content_type = null, $debug = false, $debugurl = null, bool $ssl_ignore = false, int $timeout_seconds = 30) {
    $ch = curl_init();
    $url_addition = "";

    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

    curl_setopt($ch, CURLOPT_USERPWD, $this->ImportWordpressUserName . ":" . $this->ImportWordpressApplicationPassword);

    if (!empty($getdata)) {
        $url_addition = "?";
        $ampersand = "";
        foreach ($getdata as $key => $value) {
            $url_addition .= $ampersand . $key . "=" . $value;
            $ampersand = "&";
        }
    }
    if (!empty($postdata)) {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postdata);
        $headers[] = 'Content-Type: ' . $content_type;
        if (!empty($content_disposition)) {
            $headers[] = 'Content-Disposition: '.$content_disposition;
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    }

    if ($debugurl) {
        $url = $debugurl;
    } else {
        $url = $this->shopUrl;
    }

    curl_setopt($ch, CURLOPT_URL, $url . $this->url. $this->wordpress_api_path . $endpoint . $url_addition);

    curl_setopt($ch, CURLINFO_HEADER_OUT, true);
    curl_setopt($ch, CURLOPT_VERBOSE, true);

    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, !$ssl_ignore);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, !$ssl_ignore);

    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $timeout_seconds);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout_seconds);

    $status = false;
    $retries = 0;
    while (!$status && $retries < 3) {
        $response = curl_exec($ch);
        if (curl_error($ch)) {
            $this->error[] = curl_error($ch);
        } else {
            $response = json_decode($response, associative: true);
        }
        curl_close($ch);
        $information = curl_getinfo($ch);
        $status = $information['http_code'] >= 200  && $information['http_code'] <= 299;
        $retries++;
    }

    $result = [
        'status' => $status,
        'response' => $response,
        'message' => $response['message']
    ];

    if ($debug) {
        $result['tries'] = $retries;
        $result['curl_errno'] = curl_errno($ch);
        $result['curl_error'] = curl_error($ch);
        $result['curl_getinfo'] = $information;
        $result['curl_postdata_500_bytes'] = mb_substr($postdata,0,500);
        $this->logger->debug(
                'Woocommerce Wordpress debug',
                $result
        );
    }

    return $result;
  }

      /*
     * Upload files to wordpress API
     * Returns success, files (list of files with url)
     */

    function uploadFiles($dateien) {

        $uploadFilesResult = array('success' => true, 'files' => array());

        foreach ($dateien as $datei) {

            $fileResult = [
                            'success' => true,
                            'name'=> $datei['filename'],
                            'type' => strtolower($datei['stichwort']),
                            'dateipfad' => $datei['dateipfad']
                        ];

            $postdata = file_get_contents($datei['dateipfad']);

            $result = $this->wordpress_request(
                endpoint: 'media',
                getdata: [
                    'search' => urlencode($datei['filename'])
                ],
                debug: $this->debug,
                ssl_ignore: $this->ssl_ignore
            );

            if ($result['status'] == 1) {
                $response = $result['response'];

                $file_wordpress_id = $response[0]['id'];

                if (is_numeric($file_wordpress_id)) { // File exists -> update
                    $result = $this->wordpress_request(
                        endpoint: 'media/' . $file_wordpress_id,
                        postdata: $postdata,
                        method: 'POST',
                        content_disposition: 'attachment; filename="' . $datei['filename'] . '"',
                        content_type: $datei['mimetype'] ?: 'application:octet-stream',
                        debug: $this->debug,
                        ssl_ignore: $this->ssl_ignore
                    );
                    $response = $result['response'];
                    if ($result['status'] != 1 || $response['id'] != $file_wordpress_id) {
                        $uploadFilesResult['success'] = false;
                        $fileResult['success'] = false;
                        $fileResult['status'] = 'file update failed';
                    } else {
                        $fileResult['status'] = 'updated';
                        $fileResult['wordpressid'] = $response['id'];
                        $fileResult['url'] = $response['guid']['rendered'];
                    }
                } else { // New file
                    $result = $this->wordpress_request(
                        endpoint: 'media',
                        postdata: $postdata,
                        method: 'POST',
                        content_disposition: 'attachment; filename="' . $datei['filename'] . '"',
                        content_type: $datei['mimetype'] ?: 'application:octet-stream',
                        debug: $this->debug,
                        ssl_ignore: $this->ssl_ignore
                    );
                    $response = $result['response'];
                    if ($result['status']) {
                        $fileResult['status'] = 'created';
                        $fileResult['wordpressid'] = $response['id'];
                        $fileResult['url'] = $response['guid']['rendered'];
                    } else {
                        $uploadFilesResult['success'] = false;
                        $fileResult['success'] = false;
                        $fileResult['status'] = 'file creation failed'.($result['http_code']?(" http code".$result['http_code']):' No http code returned');
            			$fileResult['result'] = $result;
		                $this->logger->error(
		                    'WooCommerce upload file',
		                    $fileResult
		                );
                    }
                }
            } else {
                $uploadFilesResult['success'] = false;
                $fileResult['success'] = false;
                $fileResult['status'] = 'media search failed';
        		$fileResult['result'] = $result;
                $this->logger->error(
	                'WooCommerce upload file',
                    $fileResult
	            );
            }
            $uploadFilesResult['files'][] = $fileResult;
        }
        $this->logger->debug(
            'WooCommerce upload files',
            $uploadFilesResult
        );

        return($uploadFilesResult);
    }
}


class WCClient
{
  /**
   * WooCommerce REST API WCClient version.
   */
  const VERSION = '3.0.0';

  /**
   * HttpClient instance.
   *
   * @var WCHttpClient
   */
  public $http;

  /** @var Logger $logger */
  public $logger;

  public $ssl_ignore = false;

  /**
   * Initialize client.
   *
   * @param string $url            Store URL.
   * @param string $consumerKey    Consumer key.
   * @param string $consumerSecret Consumer secret.
   * @param array  $options        WCOptions (version, timeout, verify_ssl).
   *
   * @throws WCHttpClientException
   */
  public function __construct($url, $consumerKey, $consumerSecret, $options = [], $logger, $ssl_ignore)
  {
    $this->http = new WCHttpClient($url, $consumerKey, $consumerSecret, $options, $logger, $ssl_ignore);
    $this->logger = $logger;
  }

  /**
   * POST method.
   *
   * @param string $endpoint API endpoint.
   * @param array  $data     WCRequest data.
   *
   * @throws WCHttpClientException
   *
   * @return array
   */
  public function post($endpoint, $data)
  {
    return $this->http->request($endpoint, 'POST', $data);
  }

  /**
   * PUT method.
   *
   * @param string $endpoint API endpoint.
   * @param array  $data     WCRequest data.
   *
   * @throws WCHttpClientException
   *
   * @return array
   */
  public function put($endpoint, $data)
  {
    return $this->http->request($endpoint, 'PUT', $data);
  }

  /**
   * GET method.
   *
   * @param string $endpoint   API endpoint.
   * @param array  $parameters WCRequest parameters.
   *
   * @throws WCHttpClientException
   *
   * @return array
   */
  public function get($endpoint, $parameters = [])
  {
    return $this->http->request($endpoint, 'GET', [], $parameters);
  }

  /**
   * DELETE method.
   *
   * @param string $endpoint   API endpoint.
   * @param array  $parameters WCRequest parameters.
   *
   * @throws WCHttpClientException
   *
   * @return array
   */
  public function delete($endpoint, $parameters = [])
  {
    return $this->http->request($endpoint, 'DELETE', [], $parameters);
  }

  /**
   * OPTIONS method.
   *
   * @param string $endpoint API endpoint.
   *
   * @throws WCHttpClientException
   *
   * @return array
   */
  public function options($endpoint)
  {
    return $this->http->request($endpoint, 'OPTIONS');
  }

  /**
   * Get the WCResponse from the most recent HTTP request.
   *
   * @return WCResponse|null
   */
  public function getLastResponse()
  {
    return $this->http->getResponse();
  }
}

class WCResponse
{
  /**
   * WCResponse code.
   *
   * @var int
   */
  private $code;

  /**
   * WCResponse headers.
   *
   * @var array
   */
  private $headers;

  /**
   * WCResponse body.
   *
   * @var string
   */
  private $body;

  /**
   * Initialize response.
   *
   * @param int    $code    WCResponse code.
   * @param array  $headers WCResponse headers.
   * @param string $body    WCResponse body.
   */
  public function __construct($code = 0, $headers = [], $body = '')
  {
    $this->code = $code;
    $this->headers = $headers;
    $this->body = $body;
  }

  /**
   * Set code.
   *
   * @param int $code WCResponse code.
   */
  public function setCode($code)
  {
    $this->code = (int) $code;
  }

  /**
   * Set headers.
   *
   * @param array $headers WCResponse headers.
   */
  public function setHeaders($headers)
  {
    $this->headers = $headers;
  }

  /**
   * Set body.
   *
   * @param string $body WCResponse body.
   */
  public function setBody($body)
  {
    $this->body = $body;
  }

  /**
   * Get code.
   *
   * @return int
   */
  public function getCode()
  {
    return $this->code;
  }

  /**
   * Get headers.
   *
   * @return array $headers WCResponse headers (keys normalized to lowercase).
   */
  public function getHeaders()
  {
    return $this->headers;
  }

  /**
   * Get a single response header by name (case-insensitive).
   *
   * @param string $name Header name (e.g. 'x-wp-totalpages').
   *
   * @return string|null Header value or null if not present.
   */
  public function getHeader($name)
  {
    $key = strtolower($name);
    return isset($this->headers[$key]) ? $this->headers[$key] : null;
  }

  /**
   * Get body.
   *
   * @return string $body WCResponse body.
   */
  public function getBody()
  {
    return $this->body;
  }
}

class WCOptions
{
  /**
   * Default WooCommerce REST API version.
   */
  const VERSION = 'wc/v3';

  /**
   * Default request timeout.
   */
  const TIMEOUT = 30;

  /**
   * Default WP API prefix.
   * Including leading and trailing slashes.
   */
  const WP_API_PREFIX = '/wp-json/';

  /**
   * Default User Agent.
   * No version number.
   */
  const USER_AGENT = 'WooCommerce API Client-PHP';

  /**
   * WCOptions.
   *
   * @var array
   */
  private $options;

  /**
   * Initialize HTTP client options.
   *
   * @param array $options Client options.
   */
  public function __construct($options)
  {
    $this->options = $options;
  }

  /**
   * Get API version.
   *
   * @return string
   */
  public function getVersion()
  {
    return isset($this->options['version']) ? $this->options['version'] : self::VERSION;
  }

  /**
   * Check if need to verify SSL.
   *
   * @return bool
   */
  public function verifySsl()
  {
    return isset($this->options['verify_ssl']) ? (bool) $this->options['verify_ssl'] : true;
  }

  /**
   * Get timeout.
   *
   * @return int
   */
  public function getTimeout()
  {
    return isset($this->options['timeout']) ? (int) $this->options['timeout'] : self::TIMEOUT;
  }

  /**
   * Basic Authentication as query string.
   * Some old servers are not able to use CURLOPT_USERPWD.
   *
   * @return bool
   */
  public function isQueryStringAuth()
  {
    return isset($this->options['query_string_auth']) ? (bool) $this->options['query_string_auth'] : false;
  }

  /**
   * Check if is WP REST API.
   *
   * @return bool
   */
  public function isWPAPI()
  {
    return isset($this->options['wp_api']) ? (bool) $this->options['wp_api'] : true;
  }

  /**
   * Custom API Prefix for WP API.
   *
   * @return string
   */
  public function apiPrefix()
  {
    return isset($this->options['wp_api_prefix']) ? $this->options['wp_api_prefix'] : self::WP_API_PREFIX;
  }

  /**
   * oAuth timestamp.
   *
   * @return string
   */
  public function oauthTimestamp()
  {
    return isset($this->options['oauth_timestamp']) ? $this->options['oauth_timestamp'] : \time();
  }

  /**
   * Custom user agent.
   *
   * @return string
   */
  public function userAgent()
  {
    return isset($this->options['user_agent']) ? $this->options['user_agent'] : self::USER_AGENT;
  }

  /**
   * Get follow redirects
   *
   * @return bool
   */
  public function getFollowRedirects()
  {
    return isset($this->options['follow_redirects']) ? (bool) $this->options['follow_redirects'] : false;
  }
}

class WCRequest
{
  /**
   * WCRequest url.
   *
   * @var string
   */
  private $url;

  /**
   * WCRequest method.
   *
   * @var string
   */
  private $method;

  /**
   * WCRequest paramenters.
   *
   * @var array
   */
  private $parameters;

  /**
   * WCRequest headers.
   *
   * @var array
   */
  private $headers;

  /**
   * WCRequest body.
   *
   * @var string
   */
  private $body;

  /**
   * Initialize request.
   *
   * @param string $url        WCRequest url.
   * @param string $method     WCRequest method.
   * @param array  $parameters WCRequest paramenters.
   * @param array  $headers    WCRequest headers.
   * @param string $body       WCRequest body.
   */
  public function __construct($url = '', $method = 'POST', $parameters = [], $headers = [], $body = '')
  {
    $this->url = $url;
    $this->method = $method;
    $this->parameters = $parameters;
    $this->headers = $headers;
    $this->body = $body;
  }

  /**
   * Set url.
   *
   * @param string $url WCRequest url.
   */
  public function setUrl($url)
  {
    $this->url = $url;
  }

  /**
   * Set method.
   *
   * @param string $method WCRequest method.
   */
  public function setMethod($method)
  {
    $this->method = $method;
  }

  /**
   * Set parameters.
   *
   * @param array $parameters WCRequest paramenters.
   */
  public function setParameters($parameters)
  {
    $this->parameters = $parameters;
  }

  /**
   * Set headers.
   *
   * @param array $headers WCRequest headers.
   */
  public function setHeaders($headers)
  {
    $this->headers = $headers;
  }

  /**
   * Set body.
   *
   * @param string $body WCRequest body.
   */
  public function setBody($body)
  {
    $this->body = $body;
  }

  /**
   * Get url.
   *
   * @return string
   */
  public function getUrl()
  {
    return $this->url;
  }

  /**
   * Get method.
   *
   * @return string
   */
  public function getMethod()
  {
    return $this->method;
  }

  /**
   * Get parameters.
   *
   * @return array
   */
  public function getParameters()
  {
    return $this->parameters;
  }

  /**
   * Get headers.
   *
   * @return array
   */
  public function getHeaders()
  {
    return $this->headers;
  }

  /**
   * Get raw headers.
   *
   * @return array
   */
  public function getRawHeaders()
  {
    $headers = [];

    foreach ($this->headers as $key => $value) {
      $headers[] = $key . ': ' . $value;
    }

    return $headers;
  }

  /**
   * Get body.
   *
   * @return string
   */
  public function getBody()
  {
    return $this->body;
  }
}

class WCOAuth
{
  /**
   * OAuth signature method algorithm.
   */
  const HASH_ALGORITHM = 'SHA256';

  /**
   * API endpoint URL.
   *
   * @var string
   */
  protected $url;

  /**
   * Consumer key.
   *
   * @var string
   */
  protected $consumerKey;

  /**
   * Consumer secret.
   *
   * @var string
   */
  protected $consumerSecret;

  /**
   * API version.
   *
   * @var string
   */
  protected $apiVersion;

  /**
   * WCRequest method.
   *
   * @var string
   */
  protected $method;

  /**
   * WCRequest parameters.
   *
   * @var array
   */
  protected $parameters;

  /**
   * Timestamp.
   *
   * @var string
   */
  protected $timestamp;

  /**
   * Initialize oAuth class.
   *
   * @param string $url            Store URL.
   * @param string $consumerKey    Consumer key.
   * @param string $consumerSecret Consumer Secret.
   * @param string $method         WCRequest method.
   * @param string $apiVersion     API version.
   * @param array  $parameters     WCRequest parameters.
   * @param string $timestamp      Timestamp.
   */
  public function __construct(
    $url,
    $consumerKey,
    $consumerSecret,
    $apiVersion,
    $method,
    $parameters = [],
    $timestamp = ''
  ) {
    $this->url = $url;
    $this->consumerKey = $consumerKey;
    $this->consumerSecret = $consumerSecret;
    $this->apiVersion = $apiVersion;
    $this->method = $method;
    $this->parameters = $parameters;
    $this->timestamp = $timestamp;
  }

  /**
   * Encode according to RFC 3986.
   *
   * @param string|array $value Value to be normalized.
   *
   * @return string
   */
  //TODO Rückgbabetyp prüfen
  protected function encode($value)
  {
    if (is_array($value)) {
      return array_map([$this, 'encode'], $value);
    } else {
      return str_replace(['+', '%7E'], [' ', '~'], rawurlencode($value));
    }
  }

  /**
   * Normalize parameters.
   *
   * @param array $parameters Parameters to normalize.
   *
   * @return array
   */
  protected function normalizeParameters($parameters)
  {
    $normalized = [];

    foreach ($parameters as $key => $value) {
      // Percent symbols (%) must be double-encoded.
      $key = $this->encode($key);
      $value = $this->encode($value);

      $normalized[$key] = $value;
    }

    return $normalized;
  }

  /**
   * Process filters.
   *
   * @param array $parameters WCRequest parameters.
   *
   * @return array
   */
  protected function processFilters($parameters)
  {
    if (isset($parameters['filter'])) {
      $filters = $parameters['filter'];
      unset($parameters['filter']);
      foreach ($filters as $filter => $value) {
        $parameters['filter[' . $filter . ']'] = $value;
      }
    }

    return $parameters;
  }

  /**
   * Get secret.
   *
   * @return string
   */
  protected function getSecret()
  {
    $secret = $this->consumerSecret;

    // Fix secret for v3 or later.
    if (!\in_array($this->apiVersion, ['v1', 'v2'])) {
      $secret .= '&';
    }

    return $secret;
  }

  /**
   * Generate oAuth1.0 signature.
   *
   * @param array $parameters WCRequest parameters including oauth.
   *
   * @return string
   */
  protected function generateOauthSignature($parameters)
  {
    $baseRequestUri = rawurlencode($this->url);

    // Extract filters.
    $parameters = $this->processFilters($parameters);

    // Normalize parameter key/values and sort them.
    $parameters = $this->normalizeParameters($parameters);
    uksort($parameters, 'strcmp');

    // Set query string.
    $queryString = implode('%26', $this->joinWithEqualsSign($parameters)); // Join with ampersand.
    $stringToSign = $this->method . '&' . $baseRequestUri . '&' . $queryString;
    $secret = $this->getSecret();

    return base64_encode(hash_hmac(self::HASH_ALGORITHM, $stringToSign, $secret, true));
  }

  /**
   * Creates an array of urlencoded strings out of each array key/value pairs.
   *
   * @param  array  $params      Array of parameters to convert.
   * @param  array  $queryParams Array to extend.
   * @param  string $key         Optional Array key to append
   * @return string              Array of urlencoded strings
   */
  protected function joinWithEqualsSign($params, $queryParams = [], $key = '')
  {
    foreach ($params as $paramKey => $paramValue) {
      if ($key) {
        $paramKey = $key . '%5B' . $paramKey . '%5D'; // Handle multi-dimensional array.
      }

      if (is_array($paramValue)) {
        //TODO Typ prüfen
        $queryParams = $this->joinWithEqualsSign($paramValue, $queryParams, $paramKey);
      } else {
        $string = $paramKey . '=' . $paramValue; // Join with equals sign.
        $queryParams[] = $this->encode($string);
      }
    }

    return $queryParams;
  }

  /**
   * Sort parameters.
   *
   * @param array $parameters Parameters to sort in byte-order.
   *
   * @return array
   */
  protected function getSortedParameters($parameters)
  {
    uksort($parameters, 'strcmp');

    foreach ($parameters as $key => $value) {
      if (is_array($value)) {
        uksort($parameters[$key], 'strcmp');
      }
    }

    return $parameters;
  }

  /**
   * Get oAuth1.0 parameters.
   *
   * @return string
   */
  public function getParameters()
  {
    $parameters = \array_merge($this->parameters, [
      'oauth_consumer_key' => $this->consumerKey,
      'oauth_timestamp' => $this->timestamp,
      'oauth_nonce' => \sha1(\microtime()),
      'oauth_signature_method' => 'HMAC-' . self::HASH_ALGORITHM,
    ]);

    // The parameters above must be included in the signature generation.
    $parameters['oauth_signature'] = $this->generateOauthSignature($parameters);

    //TODO Typ prüfen
    return $this->getSortedParameters($parameters);
  }
}

class WCHttpClientException extends \Exception
{
  /**
   * WCRequest.
   *
   * @var WCRequest
   */
  private $request;

  /**
   * WCResponse.
   *
   * @var WCResponse
   */
  private $response;

  /**
   * Initialize exception.
   *
   * @param string   $message  Error message.
   * @param int      $code     Error code.
   * @param WCRequest  $request  Request data.
   * @param WCResponse $response Response data.
   */
  public function __construct($message, $code, WCRequest $request, WCResponse $response)
  {
    parent::__construct($message, $code);

    $this->request = $request;
    $this->response = $response;
  }

  /**
   * Get request data.
   *
   * @return WCRequest
   */
  public function getRequest()
  {
    return $this->request;
  }

  /**
   * Get response data.
   *
   * @return WCResponse
   */
  public function getResponse()
  {
    return $this->response;
  }
}

class WCHttpClient
{
  /**
   * cURL handle.
   *
   * @var resource
   */
  protected $ch;

  /**
   * Store API URL.
   *
   * @var string
   */
  protected $url;

  /**
   * Consumer key.
   *
   * @var string
   */
  protected $consumerKey;

  /**
   * Consumer secret.
   *
   * @var string
   */
  protected $consumerSecret;

  /**
   * WCClient options.
   *
   * @var WCOptions
   */
  protected $options;

  /**
   * WCRequest.
   *
   * @var WCRequest
   */
  private $request;

  /**
   * WCResponse.
   *
   * @var WCResponse
   */
  private $response;

  /**
   * WCResponse headers.
   *
   * @var string
   */
  private $responseHeaders;

  /** @var Logger $logger */
  public $logger;

  public $ssl_ignore = false;

  /**
   * Initialize HTTP client.
   *
   * @param string $url            Store URL.
   * @param string $consumerKey    Consumer key.
   * @param string $consumerSecret Consumer Secret.
   * @param array  $options        WCClient options.
   *
   * @throws WCHttpClientException
   */
  public function __construct($url, $consumerKey, $consumerSecret, $options, $logger, $ssl_ignore)
  {
    if (!function_exists('curl_version')) {
      throw new WCHttpClientException('cURL is NOT installed on this server', -1, new WCRequest(), new WCResponse());
    }

    $this->options = new WCOptions($options);
    $this->url = $this->buildApiUrl($url);
    $this->consumerKey = $consumerKey;
    $this->consumerSecret = $consumerSecret;
    $this->logger = $logger;
    $this->ssl_ignore = $ssl_ignore;
  }

  /**
   * Check if is under SSL.
   *
   * @return bool
   */
  protected function isSsl()
  {
    return strpos($this->url, 'https://') === 0;

  }

  /**
   * Build API URL.
   *
   * @param string $url Store URL.
   *
   * @return string
   */
  protected function buildApiUrl($url)
  {
    $api = $this->options->isWPAPI() ? $this->options->apiPrefix() : '/wc-api/';

    return rtrim($url, '/') . $api . $this->options->getVersion() . '/';
  }

  /**
   * Build URL.
   *
   * @param string $url        URL.
   * @param array  $parameters Query string parameters.
   *
   * @return string
   */
  protected function buildUrlQuery($url, $parameters = [])
  {
    if (!empty($parameters)) {
      $url .= '?' . http_build_query($parameters);
    }

    return $url;
  }

  /**
   * Authenticate.
   *
   * @param string $url        WCRequest URL.
   * @param string $method     WCRequest method.
   * @param array  $parameters WCRequest parameters.
   *
   * @return array
   */
  protected function authenticate($url, $method, $parameters = [])
  {
    // Setup authentication.
    if ($this->isSsl()) {
      $basicAuth = new WCBasicAuth(
        $this->ch,
        $this->consumerKey,
        $this->consumerSecret,
        $this->options->isQueryStringAuth(),
        $parameters
      );
      $parameters = $basicAuth->getParameters();
    } else {
      $oAuth = new WCOAuth(
        $url,
        $this->consumerKey,
        $this->consumerSecret,
        $this->options->getVersion(),
        $method,
        $parameters,
        $this->options->oauthTimestamp()
      );
      //TODO Typ prüfen
      $parameters = $oAuth->getParameters();
    }

    return $parameters;
  }

  /**
   * Setup method.
   *
   * @param string $method WCRequest method.
   */
  protected function setupMethod($method)
  {
    if ('POST' === $method) {
      curl_setopt($this->ch, CURLOPT_POST, true);
    } elseif (in_array($method, ['PUT', 'DELETE', 'OPTIONS'])) {
      curl_setopt($this->ch, CURLOPT_CUSTOMREQUEST, $method);
    }
  }

  /**
   * Get request headers.
   *
   * @param  bool $sendData If request send data or not.
   *
   * @return array
   */
  protected function getRequestHeaders($sendData = false)
  {
    $headers = [
      'Accept' => 'application/json',
      'User-Agent' => $this->options->userAgent() . '/' . WCClient::VERSION,
    ];

    if ($sendData) {
      $headers['Content-Type'] = 'application/json;charset=utf-8';
    }

    return $headers;
  }

  /**
   * Create request.
   *
   * @param string $endpoint   WCRequest endpoint.
   * @param string $method     WCRequest method.
   * @param array  $data       WCRequest data.
   * @param array  $parameters WCRequest parameters.
   *
   * @return WCRequest
   */
  protected function createRequest($endpoint, $method, $data = [], $parameters = [])
  {
    $body = '';
    $url = $this->url . $endpoint;
    $hasData = !empty($data);

    // Setup authentication.
    $parameters = $this->authenticate($url, $method, $parameters);

    // Setup method.
    $this->setupMethod($method);

    // Include post fields.
    if ($hasData) {
      $body = json_encode($data);
      curl_setopt($this->ch, CURLOPT_POSTFIELDS, $body);
    }

    $this->request = new WCRequest(
      $this->buildUrlQuery($url, $parameters),
      $method,
      $parameters,
      $this->getRequestHeaders($hasData),
      $body
    );

    return $this->getRequest();
  }

  /**
   * Get response headers.
   *
   * @return array
   */
  protected function getResponseHeaders()
  {
    $headers = [];
    $lines = explode("\n", $this->responseHeaders);
    $lines = array_filter($lines, 'trim');

    foreach ($lines as $index => $line) {
      // Remove HTTP/xxx params.
      if (strpos($line, ': ') === false) {
        continue;
      }

      list($key, $value) = explode(': ', $line);

      $key = strtolower($key);
      $headers[$key] = isset($headers[$key]) ? $headers[$key] . ', ' . trim($value) : trim($value);
    }

    return $headers;
  }

  /**
   * Create response.
   *
   * @return WCResponse
   */
  protected function createResponse()
  {
    // Set response headers.
    $this->responseHeaders = '';
    curl_setopt($this->ch, CURLOPT_HEADERFUNCTION, function ($_, $headers) {
      $this->responseHeaders .= $headers;
      return strlen($headers);
    });

    $this->curl_debug = true;
    if ($this->curl_debug) {
        // Verbose debugging
        ob_start();
        $out = fopen('php://output', 'w');
        curl_setopt($this->ch, CURLOPT_VERBOSE, true);
        curl_setopt($this->ch, CURLOPT_STDERR, $out);
        // Verbose debugging
    }

    // Get response data.
    $body = curl_exec($this->ch);
    $code = curl_getinfo($this->ch, CURLINFO_HTTP_CODE);
    $headers = $this->getResponseHeaders();

    if ($this->curl_debug) {
        // Verbose debugging
        fclose($out);
        $debug = ob_get_clean();
        $result['postdata_500_bytes'] = mb_substr($postdata,0,500);
        $result['debug'] = $debug;
        $curlinfo = curl_getinfo($this->ch);
        // Verbose debugging

        $this->logger->debug(
        'WooCommerce debug',
        [
          'request' => $this->request,
          'response' => $this->response,
          'curlinfo' => $curlinfo,
          'result' => $result
        ]
      );
    }

    // Register response.
    $this->response = new WCResponse($code, $headers, $body);

    return $this->getResponse();
  }

  /**
   * Set default cURL settings.
   */
  protected function setDefaultCurlSettings()
  {
    if (!$this->ssl_ignore) {
      $verifySsl = $this->options->verifySsl();
    }

    $timeout = $this->options->getTimeout();
    $followRedirects = $this->options->getFollowRedirects();

    curl_setopt($this->ch, CURLOPT_SSL_VERIFYPEER, $verifySsl);
    if (!$verifySsl) {
      curl_setopt($this->ch, CURLOPT_SSL_VERIFYHOST, $verifySsl);
    }
    if ($followRedirects) {
      curl_setopt($this->ch, CURLOPT_FOLLOWLOCATION, true);
    }
    curl_setopt($this->ch, CURLOPT_CONNECTTIMEOUT, $timeout);
    curl_setopt($this->ch, CURLOPT_TIMEOUT, $timeout);
    curl_setopt($this->ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($this->ch, CURLOPT_HTTPHEADER, $this->request->getRawHeaders());
    curl_setopt($this->ch, CURLOPT_URL, $this->request->getUrl());
  }

  /**
   * Look for errors in the request.
   *
   * @throws WCHttpClientException
   *
   * @param array $parsedResponse Parsed body response.
   */
  protected function lookForErrors($parsedResponse)
  {
    // Any non-200/201/202 response code indicates an error.
    if (!in_array($this->response->getCode(), ['200', '201', '202'])) {
      $errors = isset($parsedResponse->errors) ? $parsedResponse->errors : $parsedResponse;
      $errorMessage = '';
      $errorCode = '';

      if (is_array($errors)) {
        $errorMessage = $errors[0]->message;
        $errorCode = $errors[0]->code;
      } elseif (isset($errors->message, $errors->code)) {
        $errorMessage = $errors->message;
        $errorCode = $errors->code;
      }

      $this->logger->error(
        'WooCommerce Error',
        [
          'request' => $this->request,
          'response' => $this->response
        ]
      );

      throw new WCHttpClientException(
        sprintf('Error: %s [%s]', $errorMessage, $errorCode),
        $this->response->getCode(),
        $this->request,
        $this->response
      );
    }
  }

  /**
   * Process response.
   *
   * @throws WCHttpClientException
   * @return array
   */

  protected function processResponse()
  {
    $body = $this->response->getBody();

    // Look for UTF-8 BOM and remove.
    if (0 === strpos(bin2hex(substr($body, 0, 4)), 'efbbbf')) {
      $body = substr($body, 3);
    }

    $parsedResponse = json_decode($body);

    // Test if return a valid JSON.
    if (JSON_ERROR_NONE !== json_last_error()) {
      $message = function_exists('json_last_error_msg') ? json_last_error_msg() : 'Invalid JSON returned';
      // Log the problematic body for debugging
      if (isset($this->logger)) {
        $this->logger->error('JSON Parse Error - Raw Body', [
          'body_preview' => substr($body, 0, 1000),
          'body_length' => strlen($body),
          'json_error' => $message
        ]);
      }
      throw new WCHttpClientException(
        sprintf('JSON ERROR: %s', $message),
        $this->response->getCode(),
        $this->request,
        $this->response
      );
    }

    $this->lookForErrors($parsedResponse);

    return $parsedResponse;
  }

  /**
   * Make requests.
   *
   * @param string $endpoint   WCRequest endpoint.
   * @param string $method     WCRequest method.
   * @param array  $data       WCRequest data.
   * @param array  $parameters WCRequest parameters.
   *
   * @throws WCHttpClientException
   *
   * @return array
   */
  public function request($endpoint, $method, $data = [], $parameters = [])
  {

    // Initialize cURL.
    $this->ch = curl_init();

    // Set request args.
    $request = $this->createRequest($endpoint, $method, $data, $parameters);

    // Default cURL settings.
    $this->setDefaultCurlSettings();

    // Get response.
    $response = $this->createResponse();

    // Check for cURL errors.
    if (curl_errno($this->ch)) {
      throw new WCHttpClientException('cURL Error: ' . \curl_error($this->ch), 0, $request, $response);
    }

    curl_close($this->ch);

    return $this->processResponse();
  }

  /**
   * Get request data.
   *
   * @return WCRequest
   */
  public function getRequest()
  {
    return $this->request;
  }

  /**
   * Get response data.
   *
   * @return WCResponse
   */
  public function getResponse()
  {
    return $this->response;
  }
}

class WCBasicAuth
{
  /**
   * cURL handle.
   *
   * @var resource
   */
  protected $ch;

  /**
   * Consumer key.
   *
   * @var string
   */
  protected $consumerKey;

  /**
   * Consumer secret.
   *
   * @var string
   */
  protected $consumerSecret;

  /**
   * Do query string auth.
   *
   * @var bool
   */
  protected $doQueryString;

  /**
   * WCRequest parameters.
   *
   * @var array
   */
  protected $parameters;

  /**
   * Initialize Basic Authentication class.
   *
   * @param resource $ch             cURL handle.
   * @param string   $consumerKey    Consumer key.
   * @param string   $consumerSecret Consumer Secret.
   * @param bool     $doQueryString  Do or not query string auth.
   * @param array    $parameters     WCRequest parameters.
   */
  public function __construct($ch, $consumerKey, $consumerSecret, $doQueryString, $parameters = [])
  {
    $this->ch = $ch;
    $this->consumerKey = $consumerKey;
    $this->consumerSecret = $consumerSecret;
    $this->doQueryString = $doQueryString;
    $this->parameters = $parameters;

    $this->processAuth();
  }

  /**
   * Process auth.
   */
  protected function processAuth()
  {
    if ($this->doQueryString) {
      $this->parameters['consumer_key'] = $this->consumerKey;
      $this->parameters['consumer_secret'] = $this->consumerSecret;
    } else {
      \curl_setopt($this->ch, CURLOPT_USERPWD, $this->consumerKey . ':' . $this->consumerSecret);
    }
  }

  /**
   * Get parameters.
   *
   * @return array
   */
  public function getParameters()
  {
    return $this->parameters;
  }
}
