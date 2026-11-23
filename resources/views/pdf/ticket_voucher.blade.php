<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Boleto Oficial de Entrada - ViveGo</title>
    <style>
        @page {
            margin: 0;
            size: 794px 1123px; /* Exact A4 dimensions */
        }
        * {
            box-sizing: border-box;
        }
        body {
            margin: 0;
            padding: 0;
            width: 794px;
            height: 1123px;
            font-family: "Helvetica Neue", Helvetica, Arial, sans-serif;
            background: #FFFFFF;
        }
        .page-sheet {
            position: relative;
            width: 794px;
            height: 1123px;
            overflow: hidden;
            page-break-after: always;
        }
        .page-sheet:last-child {
            page-break-after: avoid;
        }
        .bg-sheet-img {
            position: absolute;
            top: 0;
            left: 0;
            width: 794px;
            height: 1123px;
            z-index: 1;
        }
        .ticket-overlay {
            position: absolute;
            top: 0;
            left: 0;
            width: 794px;
            height: 1123px;
            z-index: 10;
        }
        .ticket-card-bg {
            position: absolute;
            top: 12px;
            left: 11px;
            width: 771px;
            height: 370px;
            background: #0D1527;
            border-radius: 18px;
            overflow: hidden;
            z-index: 11;
        }
        .el {
            position: absolute;
            z-index: 20;
        }
    </style>
</head>
<body>
    @php
        $dompdfCacheDir = storage_path('app/dompdf');
        if (!@is_dir($dompdfCacheDir)) {
            @mkdir($dompdfCacheDir, 0775, true);
        }

        $detectMimeAndExt = function (?string $bytes, ?string $pathOrUrl = null): array {
            if (!empty($bytes)) {
                $info = @getimagesizefromstring($bytes);
                if (!empty($info['mime'])) {
                    $ext = match ($info['mime']) {
                        'image/png' => 'png',
                        'image/gif' => 'gif',
                        'image/webp' => 'webp',
                        default => 'jpg',
                    };
                    return [$info['mime'], $ext];
                }
                if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) return ['image/png', 'png'];
                if (str_starts_with($bytes, "\xFF\xD8\xFF")) return ['image/jpeg', 'jpg'];
                if (str_starts_with($bytes, 'GIF8')) return ['image/gif', 'gif'];
                if (str_contains(substr($bytes, 0, 256), '<svg')) return ['image/svg+xml', 'svg'];
            }
            $lower = strtolower((string) ($pathOrUrl ?? ''));
            if (str_ends_with($lower, '.png')) return ['image/png', 'png'];
            if (str_ends_with($lower, '.gif')) return ['image/gif', 'gif'];
            if (str_ends_with($lower, '.webp')) return ['image/webp', 'webp'];
            if (str_ends_with($lower, '.svg')) return ['image/svg+xml', 'svg'];
            return ['image/jpeg', 'jpg'];
        };

        $allowedRoots = array_values(array_filter([
            @realpath(public_path()),
            @realpath(base_path()),
            @realpath(storage_path()),
        ]));

        $toDompdfLocalUri = function (string $realPath) use ($allowedRoots): ?string {
            $normReal = str_replace('\\', '/', $realPath);
            $cmpReal = DIRECTORY_SEPARATOR === '\\' ? strtolower($normReal) : $normReal;
            foreach ($allowedRoots as $root) {
                $normRoot = rtrim(str_replace('\\', '/', $root), '/') . '/';
                $cmpRoot = DIRECTORY_SEPARATOR === '\\' ? strtolower($normRoot) : $normRoot;
                if (str_starts_with($cmpReal, $cmpRoot)) {
                    return 'file://' . $normReal;
                }
            }
            return null;
        };

        $resolvedImageMemo = [];
        $resolveBase64 = function(?string $src) use (&$resolvedImageMemo, $dompdfCacheDir, $detectMimeAndExt, $toDompdfLocalUri) {
            if (empty($src)) return '';
            if (str_starts_with($src, 'data:image')) return $src;
            if (isset($resolvedImageMemo[$src])) return $resolvedImageMemo[$src];

            // Limpiar protocolo, host y query strings para buscar archivo local
            $cleanPath = parse_url($src, PHP_URL_PATH) ?: $src;
            $clean = ltrim(preg_replace('#^https?://[^/]+/#i', '', $cleanPath), '/');

            $candidates = [
                public_path($clean),
                public_path('storage/' . $clean),
                storage_path('app/public/' . $clean),
                storage_path('app/' . $clean),
                public_path(str_replace('storage/', '', $clean)),
                storage_path('app/public/' . ltrim(preg_replace('#^storage/#i', '', $clean), '/')),
                public_path('images/' . basename($clean)),
                base_path($clean),
            ];

            foreach ($candidates as $cand) {
                if (@is_file($cand) && @is_readable($cand) && @filesize($cand) > 0) {
                    $real = @realpath($cand);
                    if ($real && ($fileUri = $toDompdfLocalUri($real))) {
                        return $resolvedImageMemo[$src] = $fileUri;
                    }
                    $raw = @file_get_contents($cand);
                    if ($raw !== false && strlen($raw) > 0) {
                        [$mime] = $detectMimeAndExt($raw, $cand);
                        return $resolvedImageMemo[$src] = 'data:' . $mime . ';base64,' . base64_encode($raw);
                    }
                }
            }

            // Fallback remoto (cacheado en storage/app/dompdf para evitar descargar o duplicar base64)
            if (filter_var($src, FILTER_VALIDATE_URL)) {
                $content = null;
                if (function_exists('curl_init')) {
                    $ch = curl_init($src);
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
                    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
                    curl_setopt($ch, CURLOPT_TIMEOUT, 8);
                    curl_setopt($ch, CURLOPT_USERAGENT, 'ViveGoPDF/1.0');
                    $res = curl_exec($ch);
                    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);
                    if ($httpCode >= 200 && $httpCode < 300 && $res) {
                        $content = $res;
                    }
                }
                if (empty($content)) {
                    $ctx = @stream_context_create([
                        'http' => ['timeout' => 6, 'ignore_errors' => true],
                        'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
                    ]);
                    $rawUrl = @file_get_contents($src, false, $ctx);
                    if ($rawUrl !== false && strlen($rawUrl) > 0) {
                        $content = $rawUrl;
                    }
                }
                if (!empty($content)) {
                    [$mime, $ext] = $detectMimeAndExt($content, $src);
                    $isSvg = ($mime === 'image/svg+xml');
                    if ($isSvg || @getimagesizefromstring($content) !== false) {
                        $cacheFile = $dompdfCacheDir . '/remote_' . md5($src) . '.' . $ext;
                        if (@is_dir($dompdfCacheDir) && @is_writable($dompdfCacheDir) && @file_put_contents($cacheFile, $content) !== false) {
                            $realCache = @realpath($cacheFile);
                            if ($realCache && ($fileUri = $toDompdfLocalUri($realCache))) {
                                return $resolvedImageMemo[$src] = $fileUri;
                            }
                        }
                        return $resolvedImageMemo[$src] = 'data:' . $mime . ';base64,' . base64_encode($content);
                    }
                }
            }

            return $resolvedImageMemo[$src] = '';
        };

        $event = $sale->event;
        $template = $event?->template;
        $templateBgColor = $template?->bg_color ?: '#0D1527';

        // 1. Fondo de la hoja A4 completa
        $boletoBase64 = $resolveBase64('images/Boleto.jpg');

        // 2. Fondo del recuadro del Boleto (bg_image de la plantilla)
        $rawTicketBg = $template?->getRawOriginal('bg_image') ?? $template?->bg_image ?? $template?->background ?? null;
        $ticketBgBase64 = $resolveBase64($rawTicketBg);

        // 3. Banner del evento para el encabezado del boleto
        $bannerSrc = null;
        if (!empty($template?->elements) && is_array($template->elements)) {
            foreach ($template->elements as $el) {
                if (($el['type'] ?? '') === 'banner' && !empty($el['src'])) {
                    $bannerSrc = $el['src'];
                    break;
                }
            }
        }
        if (!$bannerSrc && !empty($template?->positions) && is_array($template->positions)) {
            foreach ($template->positions as $p) {
                if (($p['field'] ?? '') === 'banner' && !empty($p['src'])) {
                    $bannerSrc = $p['src'];
                    break;
                }
            }
        }
        if (!$bannerSrc && !empty($event?->banner_image)) {
            $bannerSrc = $event->banner_image;
        }
        $bannerBase64 = $resolveBase64($bannerSrc);

        // 4. Logo ViveGo
        $logoBase64 = $resolveBase64('images/logo.png');

        $tData = is_array($sale->tickets_data) ? $sale->tickets_data : json_decode($sale->tickets_data, true);
        $rawItems = $tData['items'] ?? (is_array($tData) ? $tData : []);
        $items = array_values(array_filter($rawItems, fn($x) => is_array($x) && (!empty($x['zone']) || !empty($x['zone_name']) || !empty($x['name']) || !empty($x['ticket_code']) || isset($x['price']))));

        // Desempaquetar items por cantidad si vienen agrupados
        $expandedItems = [];
        foreach ($items as $it) {
            $itQty = isset($it['quantity']) && (int)$it['quantity'] > 0 ? (int)$it['quantity'] : 1;
            for ($q = 0; $q < $itQty; $q++) {
                $expandedItems[] = $it;
            }
        }

        // Si hay boletos oficiales en eventTickets, sincronizar el total
        $hasEventTickets = $sale->eventTickets && $sale->eventTickets->count() > 0;
        $totalTickets = $hasEventTickets ? $sale->eventTickets->count() : (count($expandedItems) > 0 ? count($expandedItems) : max(1, (int)$sale->quantity));

        // Si totalTickets es menor que la cantidad de venta, completar hasta sale->quantity
        if (!$hasEventTickets && $totalTickets < (int)$sale->quantity) {
            $lastItem = end($expandedItems) ?: [];
            while (count($expandedItems) < (int)$sale->quantity) {
                $expandedItems[] = $lastItem;
            }
            $totalTickets = count($expandedItems);
        }

        $eventTitle = strtoupper($event?->title ?? 'CONCIERTO EN VIVO');
        $eventVenue = $event?->venue_name ?? 'LOCAL: DEJAVU DISCOTECA';
        $eventAddress = $event?->address ?? 'Av. Arenas 153- Abancay 03001';
        $eventDate = !empty($event?->event_date) ? (is_string($event->event_date) ? substr($event->event_date, 0, 10) : $event->event_date->format('Y-m-d')) : '2026-09-11';
        $eventTime = $event?->event_time ?? '18:00';
    @endphp

    @for($i = 0; $i < $totalTickets; $i++)
        @php
            $realTicket = null;
            if ($sale->eventTickets && isset($sale->eventTickets[$i])) {
                $realTicket = $sale->eventTickets[$i];
            }

            $ticketItem = $expandedItems[$i] ?? ($items[$i] ?? null);
            $rawZone = (string) ($realTicket?->zone_name ?? ($ticketItem['zone'] ?? ($ticketItem['zone_name'] ?? ($ticketItem['name'] ?? ($sale->zone_name ?? '')))));
            if (preg_match('/^(?:Mejora|Upgrade):\s*(?:.*?(?:➔|->)\s*)?(.+)/iu', $rawZone, $m)) {
                $zoneName = trim($m[1]);
            } else {
                $zoneName = $rawZone;
            }

            // Detectar y formatear butaca asignada para este ticket individual
            $seatAssigned = null;
            if ($ticketItem && !empty($ticketItem['seat'])) {
                $seatAssigned = $ticketItem['seat'];
            } elseif ($ticketItem && !empty($ticketItem['seat_label'])) {
                $seatAssigned = $ticketItem['seat_label'];
            } elseif ($ticketItem && !empty($ticketItem['seats'])) {
                $itemSeats = is_array($ticketItem['seats']) ? $ticketItem['seats'] : (json_decode($ticketItem['seats'], true) ?: []);
                $seatAssigned = $itemSeats[$i] ?? null;
            }
            if (!$seatAssigned && $realTicket && !empty($realTicket->zone_name)) {
                $zoneName = $realTicket->zone_name;
                $seatAssigned = null;
            }
            if ($seatAssigned) {
                $zoneName = formatZoneWithSeat($zoneName, $seatAssigned);
            }

            $ticketPrice = $realTicket?->unit_price ?? ($ticketItem['regular_price'] ?? ($ticketItem['price'] ?? $sale->unit_price));
            
            $numSeq = $realTicket?->ticket_number ?? ($ticketItem['ticket_number'] ?? ($sale->id ? ($sale->id + $i) : ($i + 1)));
            $ticketNumStr = $realTicket?->ticket_code ?? ($ticketItem['ticket_code'] ?? ('N° ' . str_pad($numSeq, 5, '0', STR_PAD_LEFT)));
            $hashVal = $realTicket?->validation_hash ?? ($ticketItem['validation_hash'] ?? ('VG' . strtoupper(substr(md5($sale->receipt_number . $i . $sale->id), 0, 8))));

            $nominatedFallback = (isset($tData['nominated_attendees']) && is_array($tData['nominated_attendees'])) ? ($tData['nominated_attendees'][$i] ?? null) : null;
            $ticketBuyerName = $realTicket?->buyer_name ?? ($ticketItem['buyer_name'] ?? ($nominatedFallback['name'] ?? $sale->buyer_name));
            $ticketBuyerDni = $realTicket?->buyer_dni ?? ($ticketItem['buyer_dni'] ?? ($nominatedFallback['dni'] ?? $sale->buyer_dni));

            $qrPayload = $realTicket?->qr_payload ?? ($ticketItem['qr_payload'] ?? "VIVEGO|{$sale->receipt_number}|EVT-{$sale->event_id}|DNI-{$ticketBuyerDni}|TICK-" . ($i + 1) . "|{$hashVal}");
            
            // Generación de código QR local ultra-rápida (in-memory SVG)
            $qrBase64 = '';
            try {
                $svgQr = \SimpleSoftwareIO\QrCode\Facades\QrCode::format('svg')
                    ->size(250)
                    ->margin(0)
                    ->generate($qrPayload);
                $qrBase64 = 'data:image/svg+xml;base64,' . base64_encode($svgQr);
            } catch (\Throwable $e) {
                $qrApiUrl = "https://api.qrserver.com/v1/create-qr-code/?size=250x250&margin=0&data=" . urlencode($qrPayload);
                $qrImageContent = @file_get_contents($qrApiUrl);
                if (!$qrImageContent && function_exists('curl_init')) {
                    $ch = curl_init($qrApiUrl);
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                    $qrImageContent = curl_exec($ch);
                    curl_close($ch);
                }
                $qrBase64 = $qrImageContent ? ('data:image/png;base64,' . base64_encode($qrImageContent)) : '';
            }
        @endphp

        <div class="page-sheet">
            <!-- 1. FULL PAGE A4 BACKGROUND (Boleto.jpg con Términos y Gracias por tu Compra) -->
            @if($boletoBase64)
                <img src="{{ $boletoBase64 }}" class="bg-sheet-img" alt="Boleto Background">
            @endif

            <!-- 2. TICKET CARD CONTAINER OVERLAY (Exactamente como en Taquilla) -->
            <div class="ticket-overlay">
                <!-- FONDO DEL BOLETO (Color e Imagen de la Plantilla) -->
                <div class="ticket-card-bg" style="background-color: {{ $templateBgColor }};">
                    @if($ticketBgBase64)
                        <img src="{{ $ticketBgBase64 }}" style="position: absolute; top: 0; left: 0; width: 771px; height: 370px; border-radius: 18px; object-fit: cover;" alt="Fondo Boleto">
                    @endif
                </div>

                <!-- BANNER DEL BOLETO -->
                @if($bannerBase64)
                    <div class="el" style="top: 17px; left: 110px; width: 429px; height: 87px; overflow: hidden; border-radius: 10px; z-index: 22;">
                        <img src="{{ $bannerBase64 }}" style="width: 100%; height: 100%; object-fit: cover; border-radius: 10px; display: block;" alt="Banner Ticket">
                    </div>
                @endif

                <!-- TÍTULO DEL EVENTO -->
                <div class="el" style="top: 106px; left: 165px; color: #FFFFFF; font-size: 15px; font-weight: bold; letter-spacing: 0.5px; z-index: 25;">
                    {{ $eventTitle }}
                </div>

                <!-- COMPRADOR -->
                <div class="el" style="top: 142px; left: 112px; color: #FFFFFF; font-size: 12px; font-weight: bold; z-index: 25;">
                    Comprador: {{ mb_strtoupper($ticketBuyerName ?: $sale->buyer_name, 'UTF-8') }}
                </div>

                <!-- DNI -->
                <div class="el" style="top: 164px; left: 110px; color: #FFFFFF; font-size: 12px; font-weight: bold; z-index: 25;">
                    DNI: {{ $ticketBuyerDni ?: $sale->buyer_dni }}
                </div>

                <!-- LOCAL -->
                <div class="el" style="top: 248px; left: 111px; color: #FFFFFF; font-size: 12px; font-weight: bold; z-index: 25;">
                    {{ $eventVenue }}
                </div>

                <!-- DIRECCIÓN -->
                <div class="el" style="top: 265px; left: 110px; color: #94A3B8; font-size: 12px; font-weight: bold; z-index: 25;">
                    {{ $eventAddress }}
                </div>

                <!-- FECHA -->
                <div class="el" style="top: 288px; left: 109px; color: #FFFFFF; font-size: 12px; font-weight: bold; z-index: 25;">
                    Fecha: {{ $eventDate }}
                </div>

                <!-- HORA -->
                <div class="el" style="top: 287px; left: 243px; color: #FFFFFF; font-size: 12px; z-index: 25;">
                    Hora: {{ $eventTime }}
                </div>

                <!-- ZONA -->
                <div class="el" style="top: 207px; left: 361px; color: #00D2C4; font-size: 13px; font-weight: bold; z-index: 25;">
                    Zona: {{ strtoupper((string) ($zoneName ?? '')) }}
                </div>

                <!-- PRECIO -->
                <div class="el" style="top: 229px; left: 361px; color: #10B981; font-size: 13px; font-weight: bold; z-index: 25;">
                    Precio: S/ {{ number_format((float) ($ticketPrice ?? 0), 2) }}
                </div>

                <!-- LOGO VIVEGO -->
                @if($logoBase64)
                    <div class="el" style="top: 312px; left: 154px; width: 120px; z-index: 25;">
                        <img src="{{ $logoBase64 }}" style="width: 110px; height: auto;" alt="Logo">
                    </div>
                @endif

                <!-- N° DE TICKET -->
                <div class="el" style="top: 62px; left: 588px; width: 151px; text-align: center; color: #FFFFFF; font-size: 16px; font-weight: bold; z-index: 25;">
                    {{ $ticketNumStr }}
                </div>

                <!-- QR CODE -->
                <div class="el" style="top: 97px; left: 588px; width: 125px; height: 125px; background: #FFFFFF; border-radius: 12px; padding: 6px; text-align: center; z-index: 25;">
                    @if($qrBase64)
                        <img src="{{ $qrBase64 }}" style="width: 100%; height: 100%; display: block; border-radius: 4px;" alt="QR Code">
                    @endif
                </div>

                <!-- HASH CODE -->
                <div class="el" style="top: 269px; left: 580px; width: 155px; text-align: center; color: #FFFFFF; font-family: monospace; font-size: 13px; font-weight: bold; letter-spacing: 1px; z-index: 25;">
                    {{ $hashVal }}
                </div>

                <!-- DISCLAIMER -->
                <div class="el" style="top: 300px; left: 575px; width: 174px; text-align: center; color: #64748B; font-size: 8px; line-height: 1.15; z-index: 25;">
                    La responsabilidad de este boleto es exclusiva del cliente, no compartir ni publicar. Se recomienda llevar impreso.
                </div>
            </div>
        </div>
    @endfor
</body>
</html>
