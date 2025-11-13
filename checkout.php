<?php
// checkout.php
require_once(__DIR__ . '/../init.php'); // seu include que cria $link (mysqli) e define $user_id via sessão

// Validação básica
$plano_id = intval($_GET['plano_id'] ?? 0);
if (!$plano_id) {
    echo "Plano inválido.";
    exit;
}

// Busca plano
$stmt = $link->prepare("SELECT id, sku, nome, valor, descricao_card, duracao_plano_dias FROM planos WHERE id = ?");
$stmt->bind_param("i", $plano_id);
$stmt->execute();
$plano = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$plano) {
    echo "Plano não encontrado.";
    exit;
}

// Busca public_key no DB
$stmt = $link->prepare("SELECT public_key, modo FROM config_mercadopago LIMIT 1");
$stmt->execute();
$cfg = $stmt->get_result()->fetch_assoc();
$stmt->close();
$public_key = $cfg['public_key'] ?? '';
$modo = $cfg['modo'] ?? 'sandbox';
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <title>Checkout - <?php echo htmlspecialchars($plano['nome']); ?></title>
  <script src="https://sdk.mercadopago.com/js/v2"></script>
  <style>
    /* Estilos mínimos, adapte ao seu layout */
    .card { max-width:500px; margin:40px auto; padding:20px; border:1px solid #eee; border-radius:8px; }
    .btn { display:inline-block; padding:12px 18px; background:#22c55e; color:white; border-radius:8px; cursor:pointer; text-decoration:none; }
  </style>
</head>
<body>
<div class="card">
  <h2><?php echo htmlspecialchars($plano['nome']); ?></h2>
  <p><?php echo nl2br(htmlspecialchars($plano['descricao_card'] ?? '')); ?></p>
  <p><strong>Valor: R$ <?php echo number_format($plano['valor'],2,',','.'); ?></strong></p>

  <div id="checkout-container"></div>

  <p style="margin-top:12px;">
    <button id="btn-pay" class="btn">Pagar com Mercado Pago</button>
  </p>
</div>

<script>
  // Inicializa o SDK com public_key do DB (injetado do servidor)
  const mpPublicKey = "<?php echo addslashes($public_key); ?>";
  const mp = new MercadoPago(mpPublicKey, { locale: 'pt-BR' });

  document.getElementById('btn-pay').addEventListener('click', async () => {
    // Cria preferência no servidor e retorna preference_id
    const res = await fetch('../payment/payment.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ plano_id: <?php echo (int)$plano['id']; ?> }),
      credentials: 'include' // 🔥 envia cookies/sessão junto com o fetch()
    });
    const data = await res.json();
    if (!data || !data.preference_id) {
      alert('Erro ao criar pagamento. Tente novamente.');
      return;
    }

    // Renderiza checkout dentro do container (checkout transparente)
    mp.checkout({
      preference: { id: data.preference_id },
      render: {
        container: '#checkout-container', // Indica onde será renderizado botão/checkout
        label: 'Pagar com Mercado Pago'
      }
    });
  });
</script>
</body>
</html>
