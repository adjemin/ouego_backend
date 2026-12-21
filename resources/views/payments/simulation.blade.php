<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>OUEGO — Paiement simulé</title>
    <style>
        body { font-family: system-ui, -apple-system, sans-serif; display: flex; min-height: 100vh; margin: 0;
               box-sizing: border-box; align-items: center; justify-content: center; text-align: center;
               padding: 24px; color: #1f2937; }
        .amount { font-size: 2rem; font-weight: 700; margin: 8px 0; }
        .reference { color: #6b7280; font-size: .85rem; word-break: break-all; }
        button { display: block; width: 100%; margin-top: 12px; padding: 14px 20px; border-radius: 8px;
                 border: 1px solid #111827; background: #111827; color: #fff; font-size: 1rem; cursor: pointer; }
        button.secondary { background: #fff; color: #111827; }
    </style>
</head>
<body>
<main>
    <h1>Paiement simulé</h1>
    <p>Environnement de test : aucun argent ne sera débité.</p>
    <p class="amount">{{ number_format($payment->amount, 0, ',', ' ') }} {{ $payment->currency_code }}</p>
    <p>{{ $method }}</p>
    <p class="reference">{{ $payment->payment_reference }}</p>

    {{-- Sans action : envoie à l'URL courante, donc garde le https derrière le proxy --}}
    <form method="POST">
        <button type="submit" name="result" value="success">Payer</button>
        <button type="submit" name="result" value="error" class="secondary">Faire échouer le paiement</button>
    </form>
</main>
</body>
</html>
