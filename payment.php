<?php
// payment.php (com debug temporário e resposta 100% JSON)
require_once(__DIR__ . '/../init.php'); // define $link e sessão
header('Content-Type: application/json');

// 🔍 Debug inicial
error_reporting(E_ALL);
ini_set('display_errors', 0); // evita texto fora de JSON

$debug_file = __DIR__ . '/debug_payment.log';
file_put_contents($debug_file,
    "=== NOVA CHAMADA ===\n" .
    "Sessão ativa? " . (session_status() === PHP_SESSION_ACTIVE ? 'SIM' : 'NÃO') . "\n" .
    "SESSION: " . print_r($_SESSION, true) . "\n",
    FILE_APPEND
);

// 🔸 Lê e loga o corpo recebido
$input_raw = file_get_contents('php://input');
file_put_contents($debug_file, "Input bruto: {$input_raw}\n", FILE_APPEND);
$input = json_decode($input_raw, true);

// 🔸 Validação
$plano_id = intval($input['plano_id'] ?? 0);
$user_id = intval($_SESSION['id'] ?? $_SESSION['user_id'] ?? 0);

if (!$plano_id || !$user_id) {
    file_put_contents($debug_file, "❌ Falha: dados inválidos (plano_id={$plano_id}, user_id={$user_id})\n\n", FILE_APPEND);
    echo json_encode(['error' => 'dados_invalidos', 'plano_id' => $plano_id, 'user_id' => $user_id]);
    exit;
}

// 🔸 Busca plano
$stmt = $link->prepare("SELECT id, nome, valor, sku FROM planos WHERE id = ?");
$stmt->bind_param("i", $plano_id);
$stmt->execute();
$plano = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$plano) {
    echo json_encode(['error' => 'plano_nao_encontrado']);
    exit;
}

// 🔸 Busca access_token
$stmt = $link->prepare("SELECT access_token, modo FROM config_mercadopago LIMIT 1");
$stmt->execute();
$cfg = $stmt->get_result()->fetch_assoc();
$stmt->close();

$access_token = $cfg['access_token'] ?? '';
if (!$access_token) {
    echo json_encode(['error' => 'mp_nao_configurado']);
    exit;
}

// 🔸 Insere registro inicial na tabela payments
$stmt = $link->prepare("
    INSERT INTO payments (user_id, plano_id, status, valor, metodo)
    VALUES (?, ?, 'pending', ?, 'checkout')
");
$stmt->bind_param("iid", $user_id, $plano['id'], $plano['valor']);
$stmt->execute();
$payments_id = $stmt->insert_id;
$stmt->close();

// 🔸 Cria preference no Mercado Pago
$preference_data = [
  "items" => [[
      "title" => $plano['nome'],
      "quantity" => 1,
      "unit_price" => (float)$plano['valor'],
      "currency_id" => "BRL",
      "id" => $plano['sku']
  ]],
  "external_reference" => json_encode([
      'payments_id' => $payments_id,
      'user_id' => $user_id,
      'plano_id' => $plano['id']
  ]),
  "back_urls" => [
      "success" => "https://atendimento.evolucaometalurgica.ind.br/agro/payment/success.php",
      "failure" => "https://atendimento.evolucaometalurgica.ind.br/agro/payment/failure.php",
      "pending" => "https://atendimento.evolucaometalurgica.ind.br/agro/payment/pending.php"
  ],
  "auto_return" => "approved"
];

$ch = curl_init("https://api.mercadopago.com/checkout/preferences");
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => [
        "Authorization: Bearer {$access_token}",
        "Content-Type: application/json"
    ],
    CURLOPT_POSTFIELDS => json_encode($preference_data)
]);

$res = curl_exec($ch);
$httpcode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

file_put_contents($debug_file, "HTTP {$httpcode}\nRESPOSTA: {$res}\n\n", FILE_APPEND);

if ($httpcode >= 200 && $httpcode < 300) {
    $json = json_decode($res, true);
    $preference_id = $json['id'] ?? null;

    // Atualiza payments
    $stmt = $link->prepare("UPDATE payments SET preference_id = ?, raw_response = ? WHERE id = ?");
    $stmt->bind_param("ssi", $preference_id, $res, $payments_id);
    $stmt->execute();
    $stmt->close();

    echo json_encode(['preference_id' => $preference_id]);
    exit;
} else {
    // Salva erro
    $stmt = $link->prepare("UPDATE payments SET raw_response = ? WHERE id = ?");
    $stmt->bind_param("si", $res, $payments_id);
    $stmt->execute();
    $stmt->close();

    echo json_encode(['error' => 'mp_pref_error', 'http' => $httpcode, 'res' => $res]);
    exit;
}
