<?php
/**
 * Copyright © Lyra Network.
 * This file is part of PayZen plugin for PrestaShop. See COPYING.md for license details.
 *
 * @author    Lyra Network (https://www.lyra.com/)
 * @copyright Lyra Network
 * @license   https://opensource.org/licenses/afl-3.0.php Academic Free License (AFL 3.0)
 */

use Lyranetwork\Payzen\Sdk\Form\Response as PayzenResponse;
use Lyranetwork\Payzen\Sdk\Form\Api as PayzenApi;

class PayzenRestModuleFrontController extends ModuleFrontController
{
    public $ssl = true;
    private $logger;

    public function __construct()
    {
        parent::__construct();

        $this->logger = PayzenTools::getLogger();
    }

    public function getToken()
    {
        $cart = $this->context->cart;
        $payment = new PayzenStandardPayment();

        if (Validate::isLoadedObject($cart) && ! $cart->checkQuantities()) {
            $this->logger->logWarning("Cart #{$cart->id} contains products with insufficient stock, redirect customer to cart.");
            $this->context->cookie->id_cart = $cart->id;

            $json = array(
                'status' => 'error',
                'redirectUrl' => $this->context->link->getPageLink('cart', true, null, array('action' => 'show'))
            );

            die($this->jsonEncode($json));
        }

        $last_cart_update = isset($this->context->cookie->payzen_last_cart_update) ? $this->context->cookie->payzen_last_cart_update : null;
        if ($last_cart_update && ($last_cart_update === $cart->date_upd)) {
            // Cart data did not change since last payment attempt, do not update payment token.
            PayzenTools::getLogger()->logInfo("Cart data did not change since last payment attempt, use last created token for cart #{$cart->id}.");

            $json = array('cartUnchanged' => true);
        } else {
            $this->logger->logInfo('Cart has been updated, let\'s refresh form token.');
            $token = $payment->getFormToken($cart);

            if ($token) {
                $json = array('token' => $token, 'lastCart' => $this->context->cookie->id_cart);
                $this->context->cookie->payzen_last_cart_update = $cart->date_upd;

                if (Tools::getValue('refreshIdentifierToken')) {
                    $identifierToken = $payment->getFormToken($cart, true);
                    $json['identifierToken'] = $identifierToken;
                }
            } else {
                $json = array(
                    'status' => 'error',
                    'message' => $this->module->l('Error when creating token.')
                );
            }
        }

        die($this->jsonEncode($json));
    }

    /**
     * @see FrontController::postProcess()
     */
    public function postProcess()
    {
        $is_cart_action = Tools::getValue('refreshToken') || Tools::getValue('emptyCart') || Tools::getValue('restoreCart');
        if ($is_cart_action && ! $this->isEmbeddedMode()) {
            $ip = Tools::getRemoteAddr();
            $this->logger->logWarning("{$ip} tries to access cart actions of module/payzen/rest page while embedded mode is disabled.");

            die($this->jsonEncode(array('status' => 'error')));
        }

        if ($is_cart_action && ! $this->isPostRequest()) {
            $ip = Tools::getRemoteAddr();
            $this->logger->logWarning("{$ip} tries to access cart actions of module/payzen/rest page with a non POST request.");

            die($this->jsonEncode(array('status' => 'error')));
        }

        if ($is_cart_action && ! PayzenTools::checkCsrfToken(Tools::getValue('csrfToken'))) {
            $ip = Tools::getRemoteAddr();
            $this->logger->logWarning("{$ip} tries to access cart actions of module/payzen/rest page with an invalid token.");

            die($this->jsonEncode(array('status' => 'error')));
        }

        if (Tools::getValue('refreshToken')) {
            if (! $this->context->cookie->id_cart) {
                die($this->jsonEncode('{}'));
            }

            if (Tools::getValue('emptyCart')) {
                $this->emptyCart();
            }

            $this->getToken();

            return;
        } elseif (Tools::getValue('deleteIdentifier')) {
            if (! Validate::isLoadedObject($this->context->customer) || ! $this->context->customer->isLogged()) {
                die($this->jsonEncode(array('status' => 'error')));
            }

            if (! $this->isPostRequest() || ! PayzenTools::checkCsrfToken(Tools::getValue('csrfToken'))) {
                $ip = Tools::getRemoteAddr();
                $this->logger->logWarning("{$ip} tries to delete a payment identifier with a non POST request or an invalid token.");

                die($this->jsonEncode(array('status' => 'error')));
            }

            $this->logger->logInfo("Payment identifier deleted from customer wallet for user {$this->context->customer->email}. Let's delete it from the database.");
            $this->deleteIdentifier(Tools::getValue('deleteIdentifier'));

            Tools::redirect(Context::getContext()->link->getModuleLink('payzen', 'wallet', array(), true));
        } elseif (Tools::getValue('emptyCart')) {
            $json = array('lastCart' => $this->context->cookie->id_cart);
            $this->emptyCart();

            die($this->jsonEncode($json));
        } elseif (Tools::getValue('restoreCart')) {
            $cart_id = $this->getValidCartId(Tools::getValue('restoreCart'));

            if (! $cart_id || ! $this->canRestoreCart($cart_id)) {
                $ip = Tools::getRemoteAddr();
                $requested_value = Tools::getValue('restoreCart');
                $requested_value = is_scalar($requested_value) ? Tools::substr(preg_replace('/[^0-9A-Za-z_-]/', '', (string) $requested_value), 0, 32) : gettype($requested_value);
                $this->logger->logWarning("{$ip} tries to restore a cart without being allowed to. Requested value: {$requested_value}");

                die($this->jsonEncode(array('status' => 'error')));
            }

            $this->context->cookie->id_cart = $cart_id;
            unset($this->context->cookie->payzen_emptied_cart);

            die($this->jsonEncode('{}'));
        }

        $this->logger->logInfo("User return to shop process starts.");

        if (! $this->checkRestReturnValidity()) {
            $this->logger->logError('Invalid return request received, redirect to home page.');
            Tools::redirect('index.php');
        }

        $test_mode = Configuration::get('PAYZEN_MODE') === 'TEST';
        $sha_key = $test_mode ? Configuration::get('PAYZEN_RETKEY_TEST') : Configuration::get('PAYZEN_RETKEY_PROD');

        // Use direct post content to avoid stipslashes from json data.
        $data = $_POST;

        // Check the authenticity of the request.
        if (! PayzenTools::checkHash($data, $sha_key)) {
            $ip = Tools::getRemoteAddr();
            $this->logger->logError("{$ip} tries to access module/payzen/rest page without valid signature.");

            Tools::redirect('index.php');
        }

        $answer = json_decode($data['kr-answer'], true);
        if (! is_array($answer)) {
            $this->logger->logError('Invalid return request received, redirect to home page.');
            Tools::redirect('index.php');
        }

        // Wrap payment result to use traditional order creation tunnel.
        $data = PayzenTools::convertRestResult($answer);

        /** @var PayzenResponse $response */
        $response = new PayzenResponse($data, null, null, null);

        $cart_id = (int) $response->get('order_id');
        $cart = new Cart($cart_id);

        if (! $response->getExtInfo('from_account')) {
            try {
                PayzenTools::acquireCartLock($cart_id);
                $order_id = PayzenTools::getOrderByCartId($cart_id);
            } catch (Exception $e) {
                $this->logger->logError("Payment return processing stopped for cart #$cart_id: {$e->getMessage()}");

                $this->context->cookie->payzenPayErrors = $this->module->l('Unable to process your order right now. Please check your order history before trying again.', 'submit');
                Tools::redirect('index.php?controller=order');

                return;
            }
        } else {
            $order_id = PayzenTools::getOrderByCartId($cart_id);
        }

        if (! $order_id) {
            if ($response->getExtInfo('from_account')) {
                if ($response->get('identifier') || ($response->get('identifier_status') == 'CREATED')) {
                    $this->context->cookie->payzenIdentifierOperationSuccess = $this->module->l('Payment means successfully added.', 'wallet');
                } else {
                    $this->context->cookie->payzenCreateIdentifierError = $this->module->l('Unable to add payment means to your account.', 'wallet');
                }

                Tools::redirect(Context::getContext()->link->getModuleLink('payzen', 'wallet', array(), true));
            }

            // Order has not been processed yet.
            $new_state = (int) Payzen::nextOrderState($response);

            if ($response->isAcceptedPayment()) {
                $this->logger->logWarning("Payment for cart #$cart_id has been processed by client return! This means the IPN URL did not work.");
                $this->logger->logInfo("Payment accepted for cart #$cart_id. New order state is $new_state.");

                $order = $this->module->saveOrder($cart, $new_state, $response);

                // Redirect to success page.
                $this->redirectSuccess($order, true);
            } else {
                // Payment KO.
                $save_on_failure = (Configuration::get('PAYZEN_FAILURE_MANAGEMENT') === PayzenTools::ON_FAILURE_SAVE);
                if ($save_on_failure) {
                    // Save on failure option is selected: save order and go to history page.
                    $this->logger->logWarning("Payment for order #$cart_id has been processed by client return! This means the IPN URL did not work.");
                    $this->logger->logInfo("Save on failure option is selected: save failed order for cart #$cart_id. New order state is $new_state.");

                    $order = $this->module->saveOrder($cart, $new_state, $response);

                    $this->logger->logInfo("Redirect to history page, cart ID: #$cart_id.");
                    Tools::redirect('index.php?controller=history');
                } else {
                    // Option 2 choosen: get back to checkout process.
                    $this->logger->logInfo("Payment failed, redirect to order checkout page, cart ID: #$cart_id.");

                    if (! $response->isCancelledPayment()) {
                        // ... and show message if not cancelled.
                        $this->context->cookie->payzenPayErrors = $this->module->l('Your payment was not accepted. Please, try to re-order.', 'submit');
                    }

                    $page = Configuration::get('PS_ORDER_PROCESS_TYPE') ? 'order-opc' : 'order';
                    if (version_compare(_PS_VERSION_, '1.7', '<') && ! Configuration::get('PS_ORDER_PROCESS_TYPE')) {
                        $page .= '&step=3';

                        if (version_compare(_PS_VERSION_, '1.5.1', '<')) {
                            $page .= '&cgv=1&id_carrier=' . $cart->id_carrier;
                        }
                    }

                    Tools::redirect('index.php?controller=' . $page);
                }
            }
        } else {
            // Order already registered.
            $order = new Order((int) $order_id);

            if ($response->isAcceptedPayment()) {
                // Just display a confirmation message.
                $this->logger->logInfo("Payment success confirmed for cart #$cart_id.");
                $this->redirectSuccess($order);
            } else {
                // Just redirect to order history page.
                $this->logger->logInfo("Payment failure confirmed for cart #$cart_id.");
                Tools::redirect('index.php?controller=history');
            }
        }
    }

    private function redirectSuccess($order, $check = false)
    {
        // Display a confirmation message.
        $link = 'index.php?controller=order-confirmation&id_cart=' . $order->id_cart . '&id_module=' . $this->module->id .
            '&id_order=' . $order->id . '&key=' . $order->secure_key;

        // Amount paid not equals initial amount. Error!
        if (Payzen::hasAmountError($order)) {
            $link .= '&error=yes';
        }

        if (Configuration::get('PAYZEN_MODE') === 'TEST') {
            if ($check) {
                // TEST mode (user is the webmaster): IPN did not work, so we display a warning.
                $link .= '&check_url_warn=yes';
            }

            if (PayzenTools::$plugin_features['prodfaq']) {
                $link .= '&prod_info=yes';
            }
        }

        Tools::redirect($link);
    }

    private function isPostRequest()
    {
        return isset($_SERVER['REQUEST_METHOD']) && (Tools::strtoupper($_SERVER['REQUEST_METHOD']) === 'POST');
    }

    private function isEmbeddedMode()
    {
        $standard = new PayzenStandardPayment();

        return $standard->isEmbedded();
    }

    private function emptyCart()
    {
        // Remember which cart has been emptied by this session to allow only its restoration.
        if ($this->context->cookie->id_cart) {
            $this->context->cookie->payzen_emptied_cart = (int) $this->context->cookie->id_cart;
        }

        $this->context->cookie->id_cart = null;
    }

    private function getValidCartId($value)
    {
        if (! is_string($value) && ! is_int($value)) {
            return false;
        }

        $value = (string) $value;
        if (! preg_match('/^[1-9][0-9]{0,9}$/', $value) || ! Validate::isUnsignedId($value)) {
            return false;
        }

        return (int) $value;
    }

    private function canRestoreCart($cart_id)
    {
        $cookie = $this->context->cookie;

        // Only the cart previously emptied by the current session can be restored.
        if (! isset($cookie->payzen_emptied_cart) || ((int) $cookie->payzen_emptied_cart !== $cart_id)) {
            return false;
        }

        $cart = new Cart($cart_id);
        if (! Validate::isLoadedObject($cart)) {
            return false;
        }

        if (isset($this->context->shop->id) && ((int) $cart->id_shop !== (int) $this->context->shop->id)) {
            return false;
        }

        if ($cart->orderExists()) {
            return false;
        }

        if ((int) $cart->id_customer) {
            if ((int) $cookie->id_customer !== (int) $cart->id_customer) {
                return false;
            }

            $customer = $this->context->customer;
            if ($cart->secure_key && (! Validate::isLoadedObject($customer) || ($cart->secure_key !== $customer->secure_key))) {
                return false;
            }
        } elseif (! (int) $cart->id_guest || ((int) $cookie->id_guest !== (int) $cart->id_guest)) {
            return false;
        }

        return true;
    }

    private function checkRestReturnValidity()
    {
        return Tools::getIsset('kr-hash') && Tools::getIsset('kr-hash-algorithm') && Tools::getIsset('kr-answer');
    }

    private function deleteIdentifier($identifier)
    {
        $customerId = $this->context->customer->id;
        $customerEmail = $this->context->customer->email;

        $customersConfig = PayzenTools::getArrayConfig('PAYZEN_CUSTOMERS_CONFIG');
        if (empty($customersConfig)) {
            $this->logger->logInfo("User {$customerEmail} has no saved identifier.");

            return;
        }

        $savedIdentifier = isset($customersConfig[$customerId]['standard']['n']) ? $customersConfig[$customerId]['standard']['n'] : '';
        if (! $savedIdentifier || ($savedIdentifier !== $identifier)) {
            return;
        }

        unset($customersConfig[$customerId]['standard']);
        Configuration::updateValue('PAYZEN_CUSTOMERS_CONFIG', serialize($customersConfig));

        $this->logger->logInfo("Payment identifier deleted successfully for user {$customerEmail} for standard submodule.");
        $this->context->cookie->payzenIdentifierOperationSuccess = $this->module->l('The stored means of payment was successfully deleted.', 'wallet');
    }

    private function jsonEncode($parameter)
    {
        if (method_exists('Tools', 'jsonEncode')) {
            return Tools::jsonEncode($parameter);
        }

        return json_encode($parameter);
    }
}
