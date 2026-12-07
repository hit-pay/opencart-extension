<?php
// init hitpay
require_once './system/library/hitpay-php-sdk/Request/CreatePayment.php';
require_once './system/library/hitpay-php-sdk/Request.php';
require_once './system/library/hitpay-php-sdk/Response/CreatePayment.php';
require_once './system/library/hitpay-php-sdk/Response/PaymentStatus.php';
require_once './system/library/hitpay-php-sdk/Response/DeletePaymentRequest.php';
require_once './system/library/hitpay-php-sdk/Client.php';

class ControllerExtensionPaymentHitPay extends Controller {
	public function index() {

		$data['button_confirm'] = $this->language->get('button_confirm');

		$data['action'] = $this->url->link('extension/payment/hitpay/send', '', true);

		return $this->load->view('extension/payment/hitpay', $data);
	}

	public function callback() {
            if ($this->config->get('payment_hitpay_logging')) {
                $logger = new log('hitpay.log');
                $logger->write('callback get');
                $logger->write($this->request->get);
            }

            $status = isset($this->request->get['status']) ? $this->request->get['status'] : '';
            $isPaymentUnsuccessful = $status === 'canceled' || $status === 'failed';

            if ($isPaymentUnsuccessful) {
                $this->response->redirect($this->url->link('checkout/failure', '', true));
            } else {
                
                $order_id = 0;
                
                if (isset($this->session->data['order_id'])) {
                    $order_id = (int)($this->session->data['order_id']);
                }
                
                if ($order_id == 0) {
                    if (isset($this->request->get['order_id'])) {
                        $order_id = (int)$this->request->get['order_id'];
                    }
                }
                
                $this->response->redirect($this->url->link('checkout/success', 'order_id=' . $order_id, true));
            }
	}

	public function webhook() {

            $this->logWebhook('webhook post');
            $this->logWebhook($this->request->post);

            $payload = $this->request->post;

            if (!$this->isSignedByHitPay($payload)) {
                $this->logWebhook('webhook skipped: invalid signature');
                return;
            }

            // HitPay also sends this webhook when a charge fails. Only a completed payment marks the order as paid.
            $isPaymentCompleted = isset($payload['status']) && $payload['status'] === 'completed';

            if (!$isPaymentCompleted) {
                $this->saveUnpaidStatus($payload);
                $this->logWebhook('webhook skipped: payment is not completed');
                return;
            }

            $order_id = isset($payload['reference_number']) ? (int)$payload['reference_number'] : 0;

            if ($order_id <= 0) {
                $this->logWebhook('webhook skipped: order not found');
                return;
            }

            $this->load->model('checkout/order');
            $order_info = $this->model_checkout_order->getOrder($order_id);

            if (!$order_info) {
                $this->logWebhook('webhook skipped: order not found');
                return;
            }

            if (!$this->isPaymentForOrder($payload, $order_info)) {
                $this->logWebhook('webhook skipped: amount or currency does not match the order');
                // The customer paid but the order stays unpaid, so record it even when HitPay logging is off.
                $this->log->write('HitPay: payment for order ' . $order_id . ' was not applied because its amount or currency does not match the order.');
                return;
            }

            $this->load->model('extension/payment/hitpay');

            $savedResponse = $this->model_extension_payment_hitpay->getPaymentData($order_id);
            $savedPayment = $savedResponse ? json_decode($savedResponse, true) : [];

            // Earlier versions also saved failed webhooks, so a saved row alone does not mean the order is paid.
            $isOrderAlreadyPaid = isset($savedPayment['status']) && $savedPayment['status'] === 'completed';

            if ($isOrderAlreadyPaid) {
                $this->logWebhook('webhook skipped: order is already paid');

                $paymentId = isset($payload['payment_id']) ? $payload['payment_id'] : '';
                $isAnotherPayment = !isset($savedPayment['payment_id']) || $savedPayment['payment_id'] !== $paymentId;

                if ($isAnotherPayment) {
                    // The customer paid twice for one order. Record it even when HitPay logging is off, so the merchant can refund the extra payment.
                    $this->log->write('HitPay: order ' . $order_id . ' is already paid, so payment ' . $paymentId . ' was not applied. Refund it in the HitPay dashboard.');
                }

                return;
            }

            $this->model_checkout_order->addOrderHistory($order_id, $this->config->get('payment_hitpay_order_status_id'), '', false);

            $payload['is_webhook_triggered'] = 1;
            $paymentResponse = json_encode($payload);

            if ($savedResponse) {
                $this->model_extension_payment_hitpay->replacePaymentData($order_id, $paymentResponse);
            } else {
                $this->model_extension_payment_hitpay->addPaymentData($order_id, $paymentResponse);
            }
	}

	private function isSignedByHitPay($payload) {
            $salt = $this->config->get('payment_hitpay_signature');

            if (!is_string($salt) || $salt === '') {
                return false;
            }

            if (!isset($payload['hmac']) || !is_string($payload['hmac'])) {
                return false;
            }

            $signedFields = [];

            foreach ($payload as $key => $value) {
                if (!is_string($value)) {
                    return false;
                }

                if ($key !== 'hmac') {
                    $signedFields[$key] = $value;
                }
            }

            $expectedHmac = \HitPay\Client::generateSignatureArray($salt, $signedFields);

            return hash_equals($expectedHmac, $payload['hmac']);
	}

	private function saveUnpaidStatus($payload) {
            $order_id = isset($payload['reference_number']) ? (int)$payload['reference_number'] : 0;

            if ($order_id <= 0 || !isset($payload['status'])) {
                return;
            }

            $this->load->model('checkout/order');

            if (!$this->model_checkout_order->getOrder($order_id)) {
                return;
            }

            $this->load->model('extension/payment/hitpay');

            $savedResponse = $this->model_extension_payment_hitpay->getPaymentData($order_id);
            $savedPayment = $savedResponse ? json_decode($savedResponse, true) : [];

            if (isset($savedPayment['status']) && $savedPayment['status'] === 'completed') {
                return;
            }

            // Save only the status, so the success page can show that the payment failed.
            // Without a payment_id the admin order page offers no refund for this charge.
            $statusResponse = json_encode(['status' => $payload['status']]);

            if ($savedResponse) {
                $this->model_extension_payment_hitpay->replacePaymentData($order_id, $statusResponse);
            } else {
                $this->model_extension_payment_hitpay->addPaymentData($order_id, $statusResponse);
            }
	}

	private function isPaymentForOrder($payload, $order_info) {
            if (!isset($payload['amount']) || !isset($payload['currency'])) {
                return false;
            }

            $orderAmount = $this->currency->format($order_info['total'], $order_info['currency_code'], $order_info['currency_value'], false);

            $isSameCurrency = strtoupper($payload['currency']) === strtoupper($order_info['currency_code']);
            $isSameAmount = number_format((float)$payload['amount'], 2, '.', '') === number_format((float)$orderAmount, 2, '.', '');

            return $isSameCurrency && $isSameAmount;
	}

	private function logWebhook($message) {
            if (!$this->config->get('payment_hitpay_logging')) {
                return;
            }

            $logger = new log('hitpay.log');
            $logger->write($message);
	}

	public function send() {
            
            if ($this->config->get('payment_hitpay_mode') == 'live') {
                $hitPayClient = new \HitPay\Client($this->config->get('payment_hitpay_api_key'), true);
            } else {
                $hitPayClient = new \HitPay\Client($this->config->get('payment_hitpay_api_key'), false);
            }

            $this->load->model('checkout/order');
            $this->load->model('extension/payment/hitpay');
            
            if (isset($this->session->data['order_id'])) {
                $order_id = (int)$this->session->data['order_id'];
                $order_info = $this->model_checkout_order->getOrder($order_id);
                if ($order_info) {

                    try {

                        $redirect_url = $this->url->link('extension/payment/hitpay/callback', 'order_id=' . $this->session->data['order_id'], true);

                        $payment_method = $this->config->get('payment_hitpay_title');
                        $this->model_extension_payment_hitpay->updateOrderData($order_info['order_id'], 'payment_method', $payment_method);

                        $request = new \HitPay\Request\CreatePayment();

                        $request
                            ->setAmount((float)$this->currency->format($order_info['total'], $order_info['currency_code'], $order_info['currency_value'], false))
                            ->setCurrency(strtoupper($order_info['currency_code']))
                            ->setEmail($order_info['email'])
                            ->setPurpose('Order #' . $order_info['order_id'])
                            ->setName(trim($order_info['firstname']) . ' ' . trim($order_info['lastname']))
                            ->setReferenceNumber($order_info['order_id'])
                            ->setRedirectUrl($redirect_url)
                            ->setWebhook($this->url->link('extension/payment/hitpay/webhook', '', true))
                            ->setChannel('api_opencart')
                            ;
                        $request->setChannel('api_opencart');

                        if ($this->config->get('payment_hitpay_logging')) {
                            $logger = new log('hitpay.log');
                            $logger->write('create payment request');
                            $logger->write((array)($request));
                        }

                        $result = $hitPayClient->createPayment($request);
                        header('Location: ' . $result->url);

                    } catch (\Exception $e) {
                        print_r($e->getMessage());
                    }
                }
            }
        }
        
        public function isHitpayOrder($status = false)
        {
            $order = false;
            if (isset($this->request->get['order_id'])) {
                $order_id = (int)($this->request->get['order_id']);
            } else if (isset($this->request->get['amp;order_id'])) {
                $order_id = (int)($this->request->get['amp;order_id']);
            }
            
            if ($order_id > 0) {
                $this->load->model('checkout/order');
                $order = $this->model_checkout_order->getOrder($order_id);
                
                $this->load->model('setting/setting');
                $setting = $this->model_setting_setting;
                
                if ($order && $order['payment_code'] != 'hitpay') {
                    $order = false;
                }
            }
            return $order;
        }
        
        public function getOrderId()
        {
            $order_id = false;
            if (isset($this->request->get['order_id'])) {
                $order_id = (int)($this->request->get['order_id']);
            } else if (isset($this->request->get['amp;order_id'])) {
                $order_id = (int)($this->request->get['amp;order_id']);
            }
            return $order_id;
        }
        
        public function before_checkout_success(&$route, &$data)
        {
            $this->load->model('setting/setting');
            $setting = $this->model_setting_setting;
            
             // In case the extension is disabled, do nothing
            if (!$setting->getSettingValue('payment_hitpay_status')) {
                return;
            }
            
            $order = $this->isHitpayOrder();
            
            if (!$order) {
                return;
            }
            
            $this->document->addScript('catalog/view/javascript/hitpay/js/payment.js');
            $this->document->addStyle('catalog/view/javascript/hitpay/css/loader.css');
        }

        public function after_purchase(&$route, &$data, &$output)
        {
            $this->load->model('setting/setting');
            $setting = $this->model_setting_setting;
            
             // In case the extension is disabled, do nothing
            if (!$setting->getSettingValue('payment_hitpay_status')) {
                return;
            }
            
            $order = $this->isHitpayOrder();
            
            if (!$order) {
                return;
            }

            $this->load->model('extension/payment/hitpay');

            $ajaxUrl = $this->url->link('extension/payment/hitpay/status', 'order_id=' . $order['order_id'], true);
            $ajaxUrl = str_replace('&amp;', '&', $ajaxUrl);
  
            $params = [
                'image_path' => HTTPS_SERVER .'catalog/view/theme/default/image/payment/hitpay/',
                'ajax_url' => $ajaxUrl

            ];

            $content = $this->load->view('extension/payment/hitpay_success', $params);
            $output = str_replace('<div class="buttons">', $content . '<div class="buttons">', $output);
        }

        public function status()
        {
            $status = 'wait';
            $message = '';

            try {
                $order_id = $this->getOrderId();

                if (empty($order_id) || $order_id == 0) {
                    throw new \Exception('Empty order id received.');
                }
                
                $this->load->model('extension/payment/hitpay');
                
                $metaData = $this->model_extension_payment_hitpay->getPaymentData($order_id);
                if ($metaData && !empty($metaData)) {
                    $metaData = json_decode($metaData);
                    $status = $metaData->status;
                }
            } catch (\Exception $e) {
                $status = 'error';
                $message = $e->getMessage();
            }

            $data = [
                'status' => $status,
                'message' => $message
            ];

            echo json_encode($data);
            die();
        }
}