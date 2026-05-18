<?php
/**
 * pswebhook - PrestaShop Webhook Module v2.1
 *
 * Fires real-time webhook events to n8n for all changes to:
 * - Products & combinations (create, update, delete, stock)
 * - Specific prices / promos (create, update, delete)
 * - Orders (new order, status change, carrier/tracking change)
 *
 * Tables updated in Postgres:
 *   ps.products, ps.product_combinations, ps.promos, ps.orders, ps.order_items
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class Pswebhook extends Module
{
    public function __construct()
    {
        $this->name          = 'pswebhook';
        $this->tab           = 'administration';
        $this->version       = '2.1.0';
        $this->author        = 'Custom';
        $this->need_instance = 0;
        $this->bootstrap     = true;

        parent::__construct();

        $this->displayName = $this->l('PS Webhook — n8n Sync');
        $this->description = $this->l('Sends real-time events to n8n when products, promos, stock or orders change.');
    }

    /* ─── INSTALL / UNINSTALL ─────────────────────────────────────────────── */

    public function install()
    {
        return parent::install()
            && $this->registerHook('actionProductSave')
            && $this->registerHook('actionProductDelete')
            && $this->registerHook('actionUpdateQuantity')
            && $this->registerHook('actionProductAttributeSave')
            && $this->registerHook('actionProductAttributeDelete')
            && $this->registerHook('actionSpecificPriceSave')
            && $this->registerHook('actionSpecificPriceDelete')
            && $this->registerHook('actionValidateOrder')
            && $this->registerHook('actionOrderStatusPostUpdate')
            && $this->registerHook('actionOrderCarrierUpdate');
    }

    public function uninstall()
    {
        Configuration::deleteByName('PSWEBHOOK_URL');
        Configuration::deleteByName('PSWEBHOOK_SECRET');
        return parent::uninstall();
    }

    /* ─── CONFIG PAGE ─────────────────────────────────────────────────────── */

    public function getContent()
    {
        $output = '';

        if (Tools::isSubmit('submit_pswebhook')) {
            Configuration::updateValue('PSWEBHOOK_URL',    Tools::getValue('PSWEBHOOK_URL'));
            Configuration::updateValue('PSWEBHOOK_SECRET', Tools::getValue('PSWEBHOOK_SECRET'));
            $output .= $this->displayConfirmation($this->l('Settings saved.'));
        }

        $url    = Configuration::get('PSWEBHOOK_URL',    null, null, null, '');
        $secret = Configuration::get('PSWEBHOOK_SECRET', null, null, null, '');

        $output .= '
        <form method="post">
            <div class="panel">
                <div class="panel-heading">' . $this->l('Webhook Settings') . '</div>
                <div class="form-group">
                    <label>' . $this->l('Webhook URL') . '</label>
                    <input type="text" name="PSWEBHOOK_URL" class="form-control"
                           value="' . htmlspecialchars($url) . '"
                           placeholder="https://n8n.example.com/webhook/ps-sync">
                </div>
                <div class="form-group">
                    <label>' . $this->l('HMAC Secret (optional)') . '</label>
                    <input type="text" name="PSWEBHOOK_SECRET" class="form-control"
                           value="' . htmlspecialchars($secret) . '">
                </div>
                <button type="submit" name="submit_pswebhook" class="btn btn-default pull-right">
                    ' . $this->l('Save') . '
                </button>
            </div>
        </form>';

        return $output;
    }

    /* ─── CORE SENDER ─────────────────────────────────────────────────────── */

    private function send(string $event, array $data): void
    {
        $url    = Configuration::get('PSWEBHOOK_URL');
        $secret = Configuration::get('PSWEBHOOK_SECRET');

        if (empty($url)) {
            return;
        }

        $payload = json_encode(['event' => $event, 'data' => $data]);
        $headers = ['Content-Type: application/json'];

        if (!empty($secret)) {
            $headers[] = 'X-PS-Signature: ' . hash_hmac('sha256', $payload, $secret);
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
        ]);
        curl_exec($ch);
        curl_close($ch);
    }

    /* ─── HELPERS ─────────────────────────────────────────────────────────── */

    private function getLangId(): int
    {
        return (int)Configuration::get('PS_LANG_DEFAULT');
    }

    private function buildProductPayload(Product $product): array
    {
        $langId = $this->getLangId();

        $name = is_array($product->name)
            ? ($product->name[$langId] ?? reset($product->name))
            : (string)$product->name;

        $desc = is_array($product->description)
            ? ($product->description[$langId] ?? reset($product->description) ?? '')
            : (string)($product->description ?? '');
        $desc = strip_tags((string)$desc);

        $features = [];
        foreach ($product->getFeatures() as $f) {
            $features[(string)$f['id_feature']] = (string)$f['id_feature_value'];
        }

        $hasCombos    = !empty($product->getAttributeCombinations($langId));
        $stock        = StockAvailable::getQuantityAvailableByProduct($product->id, 0);
        $priceTaxIncl = (float)Product::getPriceStatic($product->id, true, null, 2);

        return [
            'id_product'       => (int)$product->id,
            'reference'        => (string)$product->reference,
            'name'             => mb_substr((string)$name, 0, 500),
            'description'      => mb_substr($desc, 0, 5000),
            'features'         => $features,
            'stock'            => (int)$stock,
            'price_tax_incl'   => $priceTaxIncl,
            'active'           => (bool)$product->active,
            'has_combinations' => $hasCombos,
        ];
    }

    private function buildCombinationPayload(int $idProductAttribute): array
    {
        $combination = new Combination($idProductAttribute);
        $product     = new Product($combination->id_product);

        $stock       = StockAvailable::getQuantityAvailableByProduct($combination->id_product, $idProductAttribute);
        $baseExcl    = (float)$product->price;
        $ecoExcl     = (float)$product->ecotax;
        $priceImpact = (float)$combination->price;
        $finalIncl   = round(($baseExcl + $ecoExcl + $priceImpact) * 1.20, 2);

        return [
            'id_product_attribute' => (int)$idProductAttribute,
            'id_product'           => (int)$combination->id_product,
            'reference'            => (string)$combination->reference,
            'stock'                => (int)$stock,
            'price_impact'         => $priceImpact,
            'final_price'          => $finalIncl,
        ];
    }

    private function buildOrderPayload(Order $order): array
    {
        $langId = $this->getLangId();

        $stateId   = (int)$order->current_state;
        $stateName = '';
        if ($stateId > 0) {
            $state     = new OrderState($stateId, $langId);
            $stateName = is_array($state->name)
                ? ($state->name[$langId] ?? reset($state->name))
                : (string)$state->name;
        }

        $carrier     = new Carrier((int)$order->id_carrier);
        $carrierName = $carrier->name ?? null;

        $trackingNumber = null;
        $orderCarrierId = $order->getIdOrderCarrier();
        if ($orderCarrierId) {
            $oc             = new OrderCarrier((int)$orderCarrierId);
            $trackingNumber = $oc->tracking_number ?: null;
        }

        $dateAdd = $order->date_add;
        $minDate = date('Y-m-d', strtotime($dateAdd . ' +7 days'));
        $maxDate = date('Y-m-d', strtotime($dateAdd . ' +12 days'));

        return [
            'id_order'               => (int)$order->id,
            'order_reference'        => (string)$order->reference,
            'id_customer'            => (int)$order->id_customer,
            'status'                 => (string)$stateName,
            'carrier'                => $carrierName,
            'tracking_number'        => $trackingNumber,
            'estimated_delivery_min' => $minDate,
            'estimated_delivery_max' => $maxDate,
            'date_add'               => $dateAdd,
        ];
    }

    /* ─── PRODUCT HOOKS ───────────────────────────────────────────────────── */

    public function hookActionProductSave(array $params): void
    {
        $product = $params['product'] ?? null;
        if (!$product instanceof Product || !(int)$product->id) return;

        $this->send('product.upsert', $this->buildProductPayload($product));

        $langId = $this->getLangId();
        foreach ($product->getAttributeCombinations($langId) as $combo) {
            $idAttr = (int)$combo['id_product_attribute'];
            if ($idAttr > 0) {
                $this->send('combination.upsert', $this->buildCombinationPayload($idAttr));
            }
        }
    }

    public function hookActionProductDelete(array $params): void
    {
        $product = $params['product'] ?? null;
        if (!$product instanceof Product || !(int)$product->id) return;
        $this->send('product.delete', ['id_product' => (int)$product->id]);
    }

    /* ─── STOCK HOOKS ─────────────────────────────────────────────────────── */

    public function hookActionUpdateQuantity(array $params): void
    {
        $idProduct          = (int)($params['id_product'] ?? 0);
        $idProductAttribute = (int)($params['id_product_attribute'] ?? 0);
        $quantity           = (int)($params['quantity'] ?? 0);

        if (!$idProduct) return;

        if ($idProductAttribute > 0) {
            $this->send('combination.stock_update', [
                'id_product'           => $idProduct,
                'id_product_attribute' => $idProductAttribute,
                'stock'                => $quantity,
            ]);
        } else {
            $this->send('product.stock_update', [
                'id_product' => $idProduct,
                'stock'      => $quantity,
            ]);
        }
    }

    /* ─── COMBINATION HOOKS ───────────────────────────────────────────────── */

    public function hookActionProductAttributeSave(array $params): void
    {
        $idProductAttribute = (int)($params['id_product_attribute'] ?? 0);
        if (!$idProductAttribute) return;
        $this->send('combination.upsert', $this->buildCombinationPayload($idProductAttribute));
    }

    public function hookActionProductAttributeDelete(array $params): void
    {
        $idProductAttribute = (int)($params['id_product_attribute'] ?? 0);
        if (!$idProductAttribute) return;
        $this->send('combination.delete', ['id_product_attribute' => $idProductAttribute]);
    }

    /* ─── PROMO HOOKS ─────────────────────────────────────────────────────── */

    public function hookActionSpecificPriceSave(array $params): void
    {
        $sp = $params['specific_price'] ?? null;
        if (!$sp) return;

        $id        = (int)($sp->id         ?? $sp['id']         ?? 0);
        $idProduct = (int)($sp->id_product ?? $sp['id_product'] ?? 0);
        if (!$id || !$idProduct) return;

        $this->send('promo.upsert', [
            'specific_price_id'    => $id,
            'id_product'           => $idProduct,
            'id_product_attribute' => (int)($sp->id_product_attribute ?? $sp['id_product_attribute'] ?? 0),
            'reduction_type'       => (string)($sp->reduction_type ?? $sp['reduction_type'] ?? ''),
            'reduction_value'      => (float)($sp->reduction      ?? $sp['reduction']      ?? 0),
            'fixed_price'          => (float)($sp->price           ?? $sp['price']          ?? -1),
            'date_from'            => (string)($sp->from           ?? $sp['from']           ?? '0000-00-00 00:00:00'),
            'date_to'              => (string)($sp->to             ?? $sp['to']             ?? '0000-00-00 00:00:00'),
        ]);
    }

    public function hookActionSpecificPriceDelete(array $params): void
    {
        $sp = $params['specific_price'] ?? null;
        if (!$sp) return;
        $id = (int)($sp->id ?? $sp['id'] ?? 0);
        if (!$id) return;
        $this->send('promo.delete', ['specific_price_id' => $id]);
    }

    /* ─── ORDER HOOKS ─────────────────────────────────────────────────────── */

    public function hookActionValidateOrder(array $params): void
    {
        $order = $params['order'] ?? null;
        if (!$order instanceof Order || !(int)$order->id) return;

        $payload = $this->buildOrderPayload($order);

        $items = [];
        foreach ($order->getProducts() as $p) {
            $items[] = [
                'id_product'           => (int)$p['product_id'],
                'id_product_attribute' => (int)($p['product_attribute_id'] ?? 0),
                'reference'            => (string)$p['product_reference'],
                'name'                 => (string)$p['product_name'],
                'quantity'             => (int)$p['product_quantity'],
                'unit_price_tax_incl'  => (float)$p['unit_price_tax_incl'],
            ];
        }
        $payload['items'] = $items;

        $this->send('order.upsert', $payload);
    }

    public function hookActionOrderStatusPostUpdate(array $params): void
    {
        $newOrderState = $params['newOrderStatus'] ?? null;
        $idOrder       = (int)($params['id_order'] ?? 0);
        if (!$idOrder || !$newOrderState) return;

        $langId    = $this->getLangId();
        $stateName = is_array($newOrderState->name)
            ? ($newOrderState->name[$langId] ?? reset($newOrderState->name))
            : (string)$newOrderState->name;

        $this->send('order.status_update', [
            'id_order'        => $idOrder,
            'new_status_id'   => (int)$newOrderState->id,
            'new_status_name' => (string)$stateName,
        ]);
    }

    public function hookActionOrderCarrierUpdate(array $params): void
    {
        $orderCarrier = $params['order_carrier'] ?? null;
        if (!$orderCarrier) return;

        $idOrder        = (int)($orderCarrier->id_order    ?? 0);
        $idCarrier      = (int)($orderCarrier->id_carrier  ?? 0);
        $trackingNumber = (string)($orderCarrier->tracking_number ?? '');
        if (!$idOrder) return;

        $carrier     = new Carrier($idCarrier);
        $carrierName = $carrier->name ?? null;

        $this->send('order.carrier_update', [
            'id_order'        => $idOrder,
            'carrier'         => $carrierName,
            'tracking_number' => $trackingNumber ?: null,
        ]);
    }
}
