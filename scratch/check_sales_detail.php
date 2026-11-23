<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$sales = [1002, 1003, 1004, 1005, 1006];
foreach ($sales as $saleId) {
    $sale = \App\Models\TicketSale::find($saleId);
    if (!$sale) continue;
    echo "=== SALE #{$sale->id} | Event {$sale->event_id} | Rec: {$sale->receipt_number} | Buyer: {$sale->buyer_name} | Qty: {$sale->quantity} ===\n";
    $tickets = \App\Models\EventTicket::where('ticket_sale_id', $sale->id)->get();
    foreach ($tickets as $t) {
        echo "  Ticket ID: {$t->id} | Num: {$t->ticket_number} | Code: {$t->ticket_code} | Hash: {$t->validation_hash} | Used: " . ($t->is_used ? 'YES' : 'NO') . " | Type: {$t->ticket_type}\n";
        echo "     QR Payload: {$t->qr_payload}\n";
    }

    $tData = $sale->tickets_data;
    if (is_array($tData)) {
        $items = $tData['items'] ?? $tData;
        echo "  tickets_data items count: " . count($items) . "\n";
        foreach ($items as $idx => $it) {
            echo "    Item {$idx}: QR=" . ($it['qr_payload'] ?? ($it['qr'] ?? 'NONE')) . " | Hash=" . ($it['validation_hash'] ?? 'NONE') . " | Code=" . ($it['ticket_code'] ?? 'NONE') . "\n";
        }
    }
}
