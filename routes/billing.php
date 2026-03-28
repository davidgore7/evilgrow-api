<?php

// ── Crear sesión de Stripe Checkout ───────────────────────
if ($method === 'POST' && $action === 'create_checkout') {
    $userId = authCheck();
    $db     = getDb();

    $plan  = $body['plan']  ?? 'pro';
    $cycle = $body['cycle'] ?? 'monthly';
    $tool  = $body['tool']  ?? 'blackbook';

    $priceId = match (true) {
        $plan === 'pro' && $cycle === 'annual' && $tool === 'blackbook' => STRIPE_PRICE_PRO_ANNUAL,
        default                                                          => STRIPE_PRICE_PRO_MONTHLY,
    };

    $stmt = $db->prepare('SELECT email, stripe_customer_id FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        http_response_code(404);
        echo json_encode(['error' => 'Usuario no encontrado']);
        exit;
    }

    $customerId = $user['stripe_customer_id'];
    if (!$customerId) {
        try {
            $customer = \Stripe\Customer::create([
                'email'    => $user['email'],
                'metadata' => ['user_id' => $userId],
            ]);
            $customerId = $customer->id;
            $db->prepare('UPDATE users SET stripe_customer_id = ? WHERE id = ?')->execute([$customerId, $userId]);
        } catch (\Exception $e) {
            logError('stripe create_customer: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Error al crear cliente en Stripe']);
            exit;
        }
    }

    try {
        $session = \Stripe\Checkout\Session::create([
            'customer'            => $customerId,
            'mode'                => 'subscription',
            'line_items'          => [['price' => $priceId, 'quantity' => 1]],
            'success_url'         => APP_URL . '/?stripe=success',
            'cancel_url'          => APP_URL . '/?stripe=cancel',
            'allow_promotion_codes' => true,
            'automatic_tax'         => ['enabled' => true],
            'customer_update'       => ['address' => 'auto'],
            'metadata'              => ['user_id' => $userId, 'tool' => $tool],
        ]);
        echo json_encode(['url' => $session->url]);
    } catch (\Exception $e) {
        logError('stripe create_checkout: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Error al crear sesión de pago']);
    }
    exit;
}

// ── Portal de facturación de Stripe ───────────────────────
if ($method === 'POST' && $action === 'billing_portal') {
    $userId = authCheck();
    $db     = getDb();

    $stmt = $db->prepare('SELECT stripe_customer_id FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $customerId = $stmt->fetchColumn();

    if (!$customerId) {
        http_response_code(404);
        echo json_encode(['error' => 'No tienes una suscripción activa']);
        exit;
    }

    try {
        $portalSession = \Stripe\BillingPortal\Session::create([
            'customer'   => $customerId,
            'return_url' => APP_URL,
        ]);
        echo json_encode(['url' => $portalSession->url]);
    } catch (\Exception $e) {
        logError('stripe billing_portal: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Error al abrir portal de facturación']);
    }
    exit;
}

// ── Webhook de Stripe ──────────────────────────────────────
if ($action === 'stripe_webhook') {
    $sigHeader = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';

    try {
        $event = \Stripe\Webhook::constructEvent($rawInput, $sigHeader, STRIPE_WEBHOOK_SECRET);
    } catch (\Stripe\Exception\SignatureVerificationException $e) {
        logError('stripe webhook firma inválida: ' . $e->getMessage());
        http_response_code(400);
        echo json_encode(['error' => 'Firma inválida']);
        exit;
    } catch (\Exception $e) {
        logError('stripe webhook error: ' . $e->getMessage());
        http_response_code(400);
        echo json_encode(['error' => 'Error al procesar webhook']);
        exit;
    }

    $db = getDb();

    $resolverUsuario = function (string $customerId) use ($db): ?string {
        $stmt = $db->prepare('SELECT id FROM users WHERE stripe_customer_id = ?');
        $stmt->execute([$customerId]);
        return $stmt->fetchColumn() ?: null;
    };

    try {
        switch ($event->type) {

            case 'checkout.session.completed':
                $session = $event->data->object;
                if ($session->mode !== 'subscription') break;
                $userId = $resolverUsuario($session->customer);
                $whTool = $session->metadata['tool'] ?? 'blackbook';
                if ($userId && $session->subscription) {
                    $subObj   = \Stripe\Subscription::retrieve($session->subscription);
                    $renewsAt = $subObj->current_period_end ?? null;
                    $db->prepare("
                        INSERT INTO user_plans (user_id, tool, plan, stripe_customer_id, stripe_subscription_id, subscription_renews_at)
                        VALUES (?,?,?,?,?,?)
                        ON CONFLICT (user_id, tool) DO UPDATE SET
                            plan='pro', stripe_customer_id=excluded.stripe_customer_id,
                            stripe_subscription_id=excluded.stripe_subscription_id,
                            subscription_renews_at=excluded.subscription_renews_at,
                            trial_ends_at=NULL
                    ")->execute([$userId, $whTool, 'pro', $session->customer, $session->subscription, $renewsAt]);
                }
                break;

            case 'customer.subscription.updated':
                $sub    = $event->data->object;
                $userId = $resolverUsuario($sub->customer);
                $whTool = $sub->metadata['tool'] ?? 'blackbook';
                if ($userId && $sub->status === 'active') {
                    $db->prepare("
                        UPDATE user_plans SET plan='pro', trial_ends_at=NULL,
                            stripe_subscription_id=?, subscription_renews_at=?
                        WHERE user_id=? AND tool=?
                    ")->execute([$sub->id, $sub->current_period_end ?? null, $userId, $whTool]);
                }
                break;

            case 'customer.subscription.deleted':
                $sub    = $event->data->object;
                $userId = $resolverUsuario($sub->customer);
                $whTool = $sub->metadata['tool'] ?? 'blackbook';
                if ($userId) {
                    $db->prepare("
                        UPDATE user_plans SET plan='free', trial_ends_at=NULL,
                            stripe_subscription_id=NULL, subscription_renews_at=NULL
                        WHERE user_id=? AND tool=?
                    ")->execute([$userId, $whTool]);
                }
                break;

            case 'invoice.payment_failed':
                $invoice = $event->data->object;
                logError('stripe pago_fallido customer=' . $invoice->customer . ' attempt=' . $invoice->attempt_count);
                break;
        }
    } catch (\Exception $e) {
        logError('stripe webhook handler: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Error interno']);
        exit;
    }

    http_response_code(200);
    echo json_encode(['ok' => true]);
    exit;
}
