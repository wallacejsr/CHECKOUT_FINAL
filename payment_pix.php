<?php
// payment_pix.php
require_once(__DIR__ . '/../init.php');
header('Content-Type: application/json');

$input = json_decode(file_get_contents('php://input'), true);
$plano_id = intval($input['plano_id'] ?? 0);
$user_id = intval($_SESSION['user_id'] ?? 0);

if (!$plano_id || !$user_id) { echo json_encode(['error'=>'dados_incompletos']); exit; }

// busca plano
$stmt = $link->prepare("SELECT id, nome, valor, sku FROM planos WHERE id = ?");
$stmt->bind_param("i", $plano_id);
$stmt->execute();
$plano = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$plano) { echo json_encode(['error'=>'plano_nao_encontrado']); exit; }

// pega mp token
$stmt = $link->prepare("SELECT access_token FROM config_mercadopago LIMIT 1");
$stmt->execute();
$cfg = $stmt->get_result()->fetch_assoc();
$stmt->close();
$access_token = $cfg['access_token'] ?? '';
if (!$access_token) { echo json_encode(['error'=>'mp_nao_configurado']); exit; }

// payer info (puxe dados reais do usuário)
$payer = [
  "email" => $input['email'] ?? $_SESSION['user_email'] ?? null,
  "first_name" => $input['first_name'] ?? $_SESSION['user_name'] ?? null,
  "identification" => [
    "type" => "CPF",
    "number" => $input['cpf'] ?? null
  ]
];

if (!$payer['email']) { echo json_encode(['error'=>'payer_missing']); exit; }

// cria registro pending
$stmt = $link->prepare("INSERT INTO payments (user_id, plano_id, status, valor, metodo) VALUES (?, ?, 'pending', ?, 'pix')");
$stmt->bind_param("iid", $user_id, $plano['id'], $plano['valor']);
$stmt->execute();
$payments_id = $stmt->insert_id;
$stmt->close();

// monta payload para Payments API (PIX)
$payload = [
  "transaction_amount" => (float)$plano['valor'],
  "description" => $plano['nome'],
  "payment_method_id" => "pix",
  "payer" => $payer,
  "external_reference" => json_encode(['payments_id' => $payments_id])
];

$ch = curl_init("https://api.mercadopago.com/v1/payments");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
  "Authorization: Bearer {$access_token}",
  "Content-Type: application/json"
]);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
$res = curl_exec($ch);
$httpcode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

$json = json_decode($res, true);
if ($httpcode >= 200 && $httpcode < 300 && !empty($json)) {
  // payment id e qr code
  $payment_id = $json['id'] ?? null;
  $point_of_interaction = $json['point_of_interaction'] ?? null;

  $stmt = $link->prepare("UPDATE payments SET payment_id = ?, raw_response = ? WHERE id = ?");
  $raw = $res;
  $stmt->bind_param("ssi", $payment_id, $raw, $payments_id);
  $stmt->execute();
  $stmt->close();

  // retornar o QR (se existente)
  $qr = $point_of_interaction['transaction_data']['qr_code'] ?? null;
  $qr_base64 = $point_of_interaction['transaction_data']['qr_code_base64'] ?? null;

  echo json_encode(['payment_id' => $payment_id, 'qr' => $qr, 'qr_base64' => $qr_base64, 'raw' => $json]);
  exit;
} else {
  // erro
  // atualiza raw_response
  $stmt = $link->prepare("UPDATE payments SET raw_response = ? WHERE id = ?");
  $stmt->bind_param("si", $res, $payments_id);
  $stmt->execute();
  $stmt->close();
  echo json_encode(['error' => 'mp_error', 'http' => $httpcode, 'res' => $res]);
  exit;
}
