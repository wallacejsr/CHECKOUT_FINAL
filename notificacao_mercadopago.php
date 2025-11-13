<?php
require_once(__DIR__ . '/../init.php');
declare(strict_types=1);
header('Content-Type: text/plain; charset=utf-8');

/**
 * Webhook do Mercado Pago - Versão Final Segura
 * Suporte a teste (simulador) e produção real.
 */

define('MP_WEBHOOK_LOG', __DIR__ . '/webhook_log.txt');

// 🧪 Modo de teste (simulador do painel)
define('MP_ENABLE_TEST_MODE', true);

// 🔐 Verificações
define('MP_VERIFY_IP', true);
define('MP_VERIFY_SIGNATURE', !MP_ENABLE_TEST_MODE); // só exige assinatura em produção

// 🧩 Configurações do Mercado Pago
define('MP_SECRET', '369fc8600a8de6c101c68e88add3ff68b9116fa0f9b6dfd7b2c712c58b50e743'); // assinatura secreta do webhook
define('MP_DOMAINS', ['api.mercadopago.com', 'sandbox.mercadopago.com']); // usados para DNS IP lookup

// ===== Função de log =====
function mp_log(string $msg): void {
    file_put_contents(MP_WEBHOOK_LOG, date('Y-m-d H:i:s') . " - {$msg}\n", FILE_APPEND);
}

// ===== HTTPS obrigatório =====
if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
    http_response_code(403);
    echo "Requer HTTPS";
    exit;
}

// ===== Verificação de IP =====
if (MP_VERIFY_IP) {
    $client_ip = $_SERVER['REMOTE_ADDR'] ?? '';

    // 🔹 Ranges conhecidos (Google Cloud / Mercado Pago)
$known_ranges = [
    // Ranges oficiais Google Cloud (onde Mercado Pago hospeda webhooks)
    '34.0.0.0/8',
    '35.184.0.0/13',
    '35.192.0.0/10',
    '35.224.0.0/12',
    '34.64.0.0/10',
    '34.128.0.0/10',
];

    // 🔹 Busca IPs via DNS dos domínios oficiais (API e sandbox)
    $dns_ips = [];
    foreach (MP_DOMAINS as $domain) {
        $records = dns_get_record($domain, DNS_A + DNS_AAAA);
        foreach ($records as $rec) {
            if (isset($rec['ip'])) $dns_ips[] = $rec['ip'];
            if (isset($rec['ipv6'])) $dns_ips[] = $rec['ipv6'];
        }
    }

    // Função helper para comparar CIDRs
    function ip_in_range(string $ip, string $range): bool {
        if (strpos($range, '/') === false) return $ip === $range;
        list($subnet, $mask) = explode('/', $range);
        return (ip2long($ip) & ~((1 << (32 - $mask)) - 1)) === (ip2long($subnet) & ~((1 << (32 - $mask)) - 1));
    }

    $authorized = false;
    foreach ($dns_ips as $ip) {
        if ($client_ip === $ip) {
            $authorized = true;
            break;
        }
    }
    if (!$authorized) {
        foreach ($known_ranges as $range) {
            if (ip_in_range($client_ip, $range)) {
                $authorized = true;
                break;
            }
        }
    }

    if (!$authorized) {
        mp_log("Bloqueado IP não autorizado: {$client_ip}");
        http_response_code(403);
        echo "IP não autorizado";
        exit;
    }
}

// ===== Corpo da requisição =====
$raw_body = file_get_contents('php://input');
mp_log("Webhook recebido de IP {$_SERVER['REMOTE_ADDR']}: {$raw_body}");

// ===== Verificação de assinatura HMAC =====
if (MP_VERIFY_SIGNATURE) {
    $received_sig = $_SERVER['HTTP_X_HUB_SIGNATURE'] ?? '';
    if (!$received_sig) {
        mp_log("Requisição sem X-Hub-Signature");
        http_response_code(403);
        echo "Assinatura ausente";
        exit;
    }

    $computed_sig = 'sha256=' . hash_hmac('sha256', $raw_body, MP_SECRET);
    if (!hash_equals($computed_sig, $received_sig)) {
        mp_log("Assinatura inválida! Recebida={$received_sig} Calculada={$computed_sig}");
        http_response_code(403);
        echo "Assinatura inválida";
        exit;
    }
}

// ===== Decodifica JSON =====
$input = json_decode($raw_body, true);
if (!is_array($input)) {
    http_response_code(400);
    echo "JSON inválido";
    exit;
}

// ===== Identifica tipo e ID =====
$topic       = $_GET['topic'] ?? $input['type'] ?? $input['topic'] ?? null;
$resource_id = $_GET['id'] ?? ($input['data']['id'] ?? $input['id'] ?? null);

if (!$topic || !$resource_id) {
    http_response_code(400);
    mp_log("Webhook inválido: sem topic ou id");
    echo "Parâmetros insuficientes";
    exit;
}

mp_log("MP Webhook: topic={$topic}, id={$resource_id}");

// ===== Lê token do banco =====
require_once(__DIR__ . '/../init.php');
$stmt = $link->prepare("SELECT access_token FROM config_mercadopago LIMIT 1");
$stmt->execute();
$cfg = $stmt->get_result()->fetch_assoc();
$stmt->close();
$access_token = $cfg['access_token'] ?? '';
if (!$access_token) {
    http_response_code(500);
    mp_log("Access token ausente no DB");
    echo "Access token não configurado";
    exit;
}

// ===== Consulta o pagamento =====
$api_url = "https://api.mercadopago.com/v1/payments/{$resource_id}";
$ch = curl_init($api_url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
        "Authorization: Bearer {$access_token}",
        "Content-Type: application/json"
    ],
]);
$res = curl_exec($ch);
$http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($http == 404 && MP_ENABLE_TEST_MODE) {
    mp_log("Modo teste: ID {$resource_id} inexistente (simulação).");
    http_response_code(200);
    echo "ok (simulação)";
    exit;
}

if ($http < 200 || $http >= 300) {
    mp_log("Erro ao consultar MP API ({$http}) para payment {$resource_id}");
    http_response_code(500);
    echo "erro";
    exit;
}

// ===== Processa dados do pagamento =====
$payment = json_decode($res, true);
$payment_id    = $payment['id'] ?? null;
$status        = strtolower($payment['status'] ?? '');
$external_ref  = $payment['external_reference'] ?? null;
$payment_method = $payment['payment_method_id'] ?? ($payment['payment_type_id'] ?? null);
$amount        = $payment['transaction_amount'] ?? ($payment['amount'] ?? 0);
$payer_email   = $payment['payer']['email'] ?? null;
$payer_name    = trim(($payment['payer']['first_name'] ?? '') . ' ' . ($payment['payer']['last_name'] ?? ''));

// ===== Localiza ou cria registro em "payments" =====
$payments_id = null;
if ($external_ref) {
    $er = json_decode($external_ref, true);
    if (is_array($er) && isset($er['payments_id'])) $payments_id = intval($er['payments_id']);
}
if (!$payments_id && $payment_id) {
    $stmt = $link->prepare("SELECT id FROM payments WHERE payment_id = ? LIMIT 1");
    $stmt->bind_param("s", $payment_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($row) $payments_id = intval($row['id']);
}

if ($payments_id) {
    $stmt = $link->prepare("UPDATE payments 
        SET status = ?, payment_id = ?, metodo = ?, valor = ?, nome_pagador = ?, email_pagador = ?, raw_response = ? 
        WHERE id = ?");
    $stmt->bind_param("sssdsssi", $status, $payment_id, $payment_method, $amount, $payer_name, $payer_email, $res, $payments_id);
    $stmt->execute();
    $stmt->close();
} else {
    mp_log("Criando novo registro em payments (payment_id={$payment_id})");
    $stmt = $link->prepare("INSERT INTO payments (user_id, plano_id, payment_id, status, valor, metodo, raw_response) 
                            VALUES (NULL, NULL, ?, ?, ?, ?, ?)");
    $stmt->bind_param("ssdss", $payment_id, $status, $amount, $payment_method, $res);
    $stmt->execute();
    $stmt->close();
}

// ===== Atualiza assinatura se aprovado =====
if ($status === 'approved' && $payments_id) {
    $stmt = $link->prepare("SELECT user_id, plano_id FROM payments WHERE id = ?");
    $stmt->bind_param("i", $payments_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($row && intval($row['user_id']) > 0 && intval($row['plano_id']) > 0) {
        $user_id  = intval($row['user_id']);
        $plano_id = intval($row['plano_id']);

        $stmt = $link->prepare("SELECT duracao_plano_dias FROM planos WHERE id = ?");
        $stmt->bind_param("i", $plano_id);
        $stmt->execute();
        $plan_data = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $duracao = intval($plan_data['duracao_plano_dias'] ?? 30);

        $data_inicio = date('Y-m-d H:i:s');
        $data_expiracao = date('Y-m-d H:i:s', strtotime("+{$duracao} days"));

        $stmt = $link->prepare("INSERT INTO assinaturas (user_id, plano_id, data_inicio, data_expiracao, status, valor_pago) 
                                VALUES (?, ?, ?, ?, 'ativa', ?)");
        $stmt->bind_param("iissd", $user_id, $plano_id, $data_inicio, $data_expiracao, $amount);
        $stmt->execute();
        $assinatura_id = $stmt->insert_id;
        $stmt->close();

        $stmt = $link->prepare("UPDATE usuarios 
                                SET assinatura_ativa_id = ?, 
                                    creditos_anuncios_restantes = (SELECT limite_anuncios FROM planos WHERE id = ?) 
                                WHERE id = ?");
        $stmt->bind_param("iii", $assinatura_id, $plano_id, $user_id);
        $stmt->execute();
        $stmt->close();
    }
}

mp_log("Processado com sucesso: payment_id={$payment_id}, status={$status}");
http_response_code(200);
echo "ok";
exit;
