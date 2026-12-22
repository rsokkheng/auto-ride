@php
    $tz      = config('ride.local_timezone', 'Asia/Phnom_Penh');
    $code    = 'PKG-' . str_pad((string) $d->id, 6, '0', STR_PAD_LEFT);
    $payload = 'AUTORIDE:DELIVERY:' . $d->qr_token;
    $shop    = $d->partner?->partnerProfile?->business_name ?: ($d->sender_name ?: $d->partner?->name);
    $cod     = (int) $d->package_amount;
@endphp
<!DOCTYPE html>
<html lang="km">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $code }} · ROTEH</title>
    <style>
        /* 80 mm thermal roll: 72 mm printable width, page as long as needed. */
        @page { size: 80mm auto; margin: 0; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #EEE; font-family: "Noto Sans Khmer", -apple-system, "Segoe UI", Roboto, sans-serif; color: #000; }
        .label { width: 72mm; margin: 12px auto; padding: 3mm; background: #fff; font-size: 11pt; line-height: 1.35; }
        .brand { display: flex; justify-content: space-between; align-items: baseline; border-bottom: 2px solid #000; padding-bottom: 1.5mm; }
        .brand b { font-size: 15pt; letter-spacing: .5px; }
        .code { font: 700 13pt/1.2 ui-monospace, Menlo, monospace; }
        .qr { text-align: center; margin: 2.5mm 0 1mm; }
        .qr canvas { width: 46mm; height: 46mm; image-rendering: pixelated; }
        .sec { border-top: 1px dashed #000; padding: 1.8mm 0; }
        .k { font-size: 8.5pt; text-transform: uppercase; letter-spacing: .4px; }
        .big { font-size: 13pt; font-weight: 700; }
        .cod { border: 2px solid #000; text-align: center; padding: 2mm; margin: 2mm 0; }
        .cod .big { font-size: 17pt; }
        .muted { font-size: 8.5pt; }
        .actions { text-align: center; margin: 10px; }
        .actions button { font-size: 16px; padding: 10px 28px; border: 0; border-radius: 10px; background: #00B14F; color: #fff; }
        @media print { body { background: #fff; } .label { margin: 0; } .actions { display: none; } }
    </style>
</head>
<body>
<div class="actions"><button onclick="window.print()">🖨 Print · បោះពុម្ព</button></div>

<div class="label">
    <div class="brand"><b>ROTEH</b><span class="code">{{ $code }}</span></div>

    <div class="qr"><canvas id="qr" data-payload="{{ $payload }}"></canvas></div>
    @if($d->service_option === 'express')
        <div class="big" style="text-align:center">⚡ EXPRESS · រហ័ស</div>
    @endif

    <div class="sec">
        <div class="k">To · អ្នកទទួល</div>
        <div class="big">{{ $d->recipient_name }}</div>
        <div class="big">{{ $d->recipient_phone }}</div>
        <div>{{ $d->dropoff_address }}</div>
    </div>

    <div class="cod">
        @if($cod > 0)
            <div class="k">Collect from receiver · ប្រមូលពីអ្នកទទួល</div>
            <div class="big">{{ number_format($cod) }} ៛</div>
        @else
            <div class="big">NO COD · មិនប្រមូលប្រាក់</div>
        @endif
    </div>

    <div class="sec">
        <div class="k">From · អ្នកផ្ញើ</div>
        <div><b>{{ $shop }}</b>@if($d->sender_phone) · {{ $d->sender_phone }}@endif</div>
        @if($d->partner_reference)<div>Ref: {{ $d->partner_reference }}</div>@endif
    </div>

    @if($d->package_details || $d->notes)
        <div class="sec">
            @if($d->package_details)<div>{{ $d->package_details }}</div>@endif
            @if($d->notes)<div class="muted">{{ $d->notes }}</div>@endif
        </div>
    @endif

    <div class="sec muted">{{ $d->created_at?->copy()->setTimezone($tz)->format('d/m/Y H:i') }} · {{ ucfirst((string) $d->package_size) }}</div>
</div>

<script src="https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.js"></script>
<script>
(function () {
    const canvas = document.getElementById('qr');
    const qr = qrcode(0, 'M');
    qr.addData(canvas.dataset.payload);
    qr.make();
    const n = qr.getModuleCount(), quiet = 2, cell = 8, px = (n + quiet * 2) * cell;
    canvas.width = canvas.height = px;
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, px, px);
    ctx.fillStyle = '#000';
    for (let r = 0; r < n; r++)
        for (let c = 0; c < n; c++)
            if (qr.isDark(r, c)) ctx.fillRect((c + quiet) * cell, (r + quiet) * cell, cell, cell);
})();
</script>
</body>
</html>
