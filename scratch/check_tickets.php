<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$tickets = \App\Models\EventTicket::orderBy('id', 'desc')->take(15)->get();
echo "--- LATEST EVENT TICKETS ---\n";
foreach ($tickets as $t) {
    echo "ID: {$t->id} | Evt: {$t->event_id} | Sale: {$t->ticket_sale_id} | Num: {$t->ticket_number} | Code: {$t->ticket_code} | Used: " . ($t->is_used ? "YES" : "NO") . " | CheckedInAt: {$t->checked_in_at}\n";
    echo "  ValidationHash: {$t->validation_hash}\n";
    echo "  QRPayload: {$t->qr_payload}\n";
}

$sales = \App\Models\TicketSale::orderBy('id', 'desc')->take(5)->get();
echo "\n--- LATEST TICKET SALES ---\n";
foreach ($sales as $s) {
    echo "Sale ID: {$s->id} | Evt: {$s->event_id} | Rec: {$s->receipt_number} | Qty: {$s->quantity} | Buyer: {$s->buyer_name}\n";
    $tCount = \App\Models\EventTicket::where('ticket_sale_id', $s->id)->count();
    $usedCount = \App\Models\EventTicket::where('ticket_sale_id', $s->id)->where('is_used', true)->count();
    echo "  Total tickets in DB: {$tCount} | Used tickets: {$usedCount}\n";
}
