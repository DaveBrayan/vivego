<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$sale = \App\Models\TicketSale::find(1002);
$view = view('pdf.ticket_voucher', ['sale' => $sale])->render();

// Extract the QR payloads generated in the PDF
preg_match_all('/data=([^"&]+)/', $view, $matches);
echo "QR payloads in PDF for Sale 1002:\n";
foreach ($matches[1] as $idx => $m) {
    echo "  Page " . ($idx + 1) . ": " . urldecode($m) . "\n";
}

// Or if svg was generated:
preg_match_all('/data:image\/svg\+xml;base64,([^"]+)/', $view, $svgMatches);
echo "SVG QR payloads in PDF for Sale 1002:\n";
foreach ($svgMatches[1] as $idx => $b64) {
    $svg = base64_decode($b64);
    // extract any text or we can just see what $realTicket was in each iteration
}
