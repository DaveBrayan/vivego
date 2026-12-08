<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\Company;
use App\Models\Event;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;

class EventDetailController extends Controller
{
    /**
     * Muestra la vista detallada de un evento público para compra de entradas.
     */
    public function show(string $slug): View
    {
        $monthsEs = [
            1 => 'Ene', 2 => 'Feb', 3 => 'Mar', 4 => 'Abr', 5 => 'May', 6 => 'Jun',
            7 => 'Jul', 8 => 'Ago', 9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Dic'
        ];
        $daysEs = [
            0 => 'Dom', 1 => 'Lun', 2 => 'Mar', 3 => 'Mié', 4 => 'Jue', 5 => 'Vie', 6 => 'Sáb'
        ];

        // Buscar evento en la base de datos por slug o por ID
        $eventModel = Event::where('slug', $slug)->orWhere('id', $slug)->first();

        if (!$eventModel) {
            // Buscar por coincidencia parcial de slug si tiene sufijo numérico
            $eventModel = Event::where('slug', 'LIKE', '%' . $slug . '%')->first();
        }

        if (!$eventModel && preg_match('/^(.+)-\d+$/', $slug, $slugMatch)) {
            // Fallback por si el slug cambió tras editar el evento (ej: de sufijo aleatorio a -{id})
            $eventModel = Event::where('slug', 'LIKE', $slugMatch[1] . '-%')
                ->orderBy('id', 'desc')
                ->first();
        }

        if ($eventModel) {
            $isDraft = ($eventModel->status === 'Borrador' || $eventModel->status === 'draft');
            if ($isDraft && !auth()->check()) {
                abort(404, 'Este evento se encuentra en modo borrador y aún no está disponible para el público.');
            }

            // Formatear Fecha y Hora
            $formattedDate = "Sáb 15 Nov, '26";
            $rawDate = $eventModel->event_date;
            $rawTime = $eventModel->event_time ?: '20:00 HRS';

            if (!empty($rawDate)) {
                try {
                    $dt = Carbon::parse($rawDate);
                    $dayName = $daysEs[(int)$dt->format('w')] ?? 'Sáb';
                    $dayNum = $dt->format('d');
                    $monthName = $monthsEs[(int)$dt->format('m')] ?? 'Ago';
                    $yearShort = substr($dt->format('Y'), -2);
                    $formattedDate = "{$dayName} {$dayNum} {$monthName}, '{$yearShort}";
                } catch (\Throwable $e) {
                    $formattedDate = (string) $rawDate;
                }
            }

            // Normalizar hora
            $timeDisplay = $rawTime;
            if (!str_contains(strtoupper($timeDisplay), 'HRS') && !str_contains(strtoupper($timeDisplay), 'PM') && !str_contains(strtoupper($timeDisplay), 'AM')) {
                $timeDisplay .= ' HRS';
            }

            // Comprobar si existe Campaña Promocional Activa (ej: Black Friday) para este evento
            $activeCampaign = Campaign::getActiveForEvent($eventModel->id);

            // Zonas y Tipos de Entrada con Soporte de Subsectores, Preventa Activa, Campañas Comerciales y Control de Stock
            $zones = is_array($eventModel->zones) ? $eventModel->zones : (is_string($eventModel->zones) ? json_decode($eventModel->zones, true) : []);
            $sellableZones = !empty($zones) ? Event::expandZonesWithSubsectors($zones, false) : [];
            $tickets = [];
            $today = date('Y-m-d');
            $zoneStatusById = [];
            $zoneStatusByName = [];

            if (!empty($sellableZones)) {
                foreach ($sellableZones as $idx => $zone) {
                    $zoneName = $zone['name'] ?? $zone['capacity_type'] ?? ('Zona ' . ($idx + 1));
                    $cleanZoneName = strtoupper(trim($zoneName));

                    // Omitir elementos decorativos o no comercializables (Escenario / Tarima / Áreas estructurales)
                    if ($cleanZoneName === 'ESCENARIO' || $cleanZoneName === 'TARIMA' || str_contains($cleanZoneName, 'ESCENARIO') || str_contains($cleanZoneName, 'TARIMA') || ($zone['capacity_type'] ?? '') === 'Escenario' || ($zone['type'] ?? '') === 'stage' || !empty($zone['is_stage']) || !empty($zone['is_area'])) {
                        continue;
                    }

                    $splitSettings = is_array($eventModel->quota_split_settings) ? $eventModel->quota_split_settings : (json_decode($eventModel->quota_split_settings ?? '[]', true) ?: []);
                    $isSplitActive = !empty($splitSettings['enabled']);
                    $eventSalesType = $eventModel->sales_type ?? 'ambos';

                    $regularPrice = isset($zone['price']) ? (float)$zone['price'] : 50.00;
                    $capacityVal = isset($zone['capacity']) ? (int)$zone['capacity'] : 100;

                    $isDigitalDisabled = false;
                    $statusType = 'available';
                    $statusBadge = null;
                    $statusMessage = null;

                    // Si la venta del evento es exclusivamente física (presencial)
                    if ($eventSalesType === 'fisica') {
                        $isDigitalDisabled = true;
                        $capacityVal = 0;
                        $statusType = 'digital_unavailable';
                        $statusBadge = '🔒 SOLO FÍSICA';
                        $statusMessage = 'No disponible para venta digital';
                    } elseif ($isSplitActive) {
                        $cleanZ = strtoupper(trim(preg_replace('/\s*\([^)]+\)/', '', $zoneName)));
                        $szConfig = null;
                        if (!empty($splitSettings['zones']) && is_array($splitSettings['zones'])) {
                            foreach ($splitSettings['zones'] as $sz) {
                                if (!empty($sz['name']) && strtoupper(trim(preg_replace('/\s*\([^)]+\)/', '', $sz['name']))) === $cleanZ) {
                                    $szConfig = $sz;
                                    break;
                                }
                            }
                        }

                        $physicalCap = isset($szConfig['physical']) && is_numeric($szConfig['physical']) ? (int) $szConfig['physical'] : 0;
                        $virtualCap = null;
                        if ($szConfig && isset($szConfig['virtual']) && is_numeric($szConfig['virtual'])) {
                            $virtualCap = (int) $szConfig['virtual'];
                        } elseif (isset($zone['virtual_capacity']) && is_numeric($zone['virtual_capacity'])) {
                            $virtualCap = (int) $zone['virtual_capacity'];
                        }

                        if ($virtualCap !== null) {
                            $capacityVal = $virtualCap;
                        }

                        // Si en división de aforo el cupo virtual es 0 pero tiene cupo físico o total
                        if ($virtualCap !== null && $virtualCap <= 0 && ($physicalCap > 0 || (int)($zone['capacity'] ?? 0) > 0)) {
                            $isDigitalDisabled = true;
                            $statusType = 'digital_unavailable';
                            $statusBadge = '🔒 SOLO FÍSICA';
                            $statusMessage = 'No disponible para venta digital';
                        }
                    }

                    // Calcular ventas registradas si existe la tabla (SOLO boletos con venta efectiva asociada)
                    $soldCount = 0;
                    try {
                        $cleanBaseZone = strtoupper(trim(preg_replace('/\s*\([^)]+\)/', '', $zoneName)));
                        if (\Illuminate\Support\Facades\Schema::hasTable('event_tickets')) {
                            $soldQ = \Illuminate\Support\Facades\DB::table('event_tickets')
                                ->where('event_id', $eventModel->id)
                                ->where(function($q) use ($zoneName, $cleanBaseZone) {
                                    $q->where('zone_name', $zoneName)
                                      ->orWhere('zone_name', 'LIKE', $zoneName . ' (%')
                                      ->orWhere('zone_name', 'LIKE', $cleanBaseZone . ' (%')
                                      ->orWhere('zone_name', $cleanBaseZone);
                                })
                                ->whereNotNull('ticket_sale_id')
                                ->where('status', '!=', 'upgraded')
                                ->where('status', '!=', 'cancelled');
                            
                            if ($isSplitActive) {
                                $soldQ->where('ticket_type', 'digital');
                            }
                            $soldCount = (int) $soldQ->count();
                        }
                        if ($soldCount === 0 && \Illuminate\Support\Facades\Schema::hasTable('ticket_sales')) {
                            $soldCount = (int) \Illuminate\Support\Facades\DB::table('ticket_sales')
                                ->where('event_id', $eventModel->id)
                                ->where(function($q) use ($zoneName, $cleanBaseZone) {
                                    $q->where('zone_name', $zoneName)
                                      ->orWhere('ticket_type', $zoneName)
                                      ->orWhere('zone_name', 'LIKE', $cleanBaseZone . '%');
                                })
                                ->where('status', '!=', 'upgraded')
                                ->where('status', '!=', 'cancelled')
                                ->sum('quantity');
                        }
                    } catch (\Exception $e) {
                        $soldCount = 0;
                    }

                    // La capacidad total de la zona es la configurada, y la disponible es descontando las ventas
                    $totalCapacityVal = max(0, $capacityVal);
                    $remainingCapacity = max(0, $totalCapacityVal - $soldCount);

                    if ($isDigitalDisabled) {
                        $isAvailable = false;
                    } else {
                        if ($remainingCapacity <= 0) {
                            $isAvailable = false;
                            $statusType = 'sold_out';
                            $statusBadge = '🚫 AGOTADO';
                            $statusMessage = 'Entradas agotadas';
                        } else {
                            $isAvailable = true;
                            $statusType = 'available';
                        }
                    }

                    $statusPayload = [
                        'is_digital_disabled' => $isDigitalDisabled,
                        'is_available' => $isAvailable,
                        'available' => $isAvailable,
                        'status_type' => $statusType,
                        'status_badge' => $statusBadge,
                        'status_message' => $statusMessage,
                    ];

                    if (!empty($zone['id'])) {
                        $zoneStatusById[(string) $zone['id']] = $statusPayload;
                    }
                    $zoneStatusByName[strtoupper(trim($zoneName))] = $statusPayload;

                    // Datos de Preventa
                    $hasPresale = !empty($zone['has_presale']) && ($zone['has_presale'] === true || $zone['has_presale'] === 1 || $zone['has_presale'] === '1' || $zone['has_presale'] === 'true');
                    $discountPercent = isset($zone['presale_discount']) ? (float)$zone['presale_discount'] : 0;
                    $presaleStart = !empty($zone['presale_start_date']) ? $zone['presale_start_date'] : null;
                    $presaleEnd = !empty($zone['presale_end_date']) ? $zone['presale_end_date'] : null;
                    $presaleStock = isset($zone['presale_stock']) && $zone['presale_stock'] !== '' ? (int)$zone['presale_stock'] : null;

                    $isPresaleActive = false;
                    if ($isAvailable && $hasPresale && $discountPercent > 0) {
                        $dateValid = true;
                        if ($presaleStart && $today < $presaleStart) {
                            $dateValid = false;
                        }
                        if ($presaleEnd && $today > $presaleEnd) {
                            $dateValid = false;
                        }
                        if ($presaleStock !== null && $presaleStock <= 0) {
                            $dateValid = false;
                        }

                        if ($dateValid) {
                            $isPresaleActive = true;
                        }
                    }

                    $presalePrice = $regularPrice;
                    if ($isPresaleActive) {
                        if (isset($zone['presale_price']) && (float)$zone['presale_price'] > 0) {
                            $presalePrice = (float)$zone['presale_price'];
                        } else {
                            $presalePrice = round($regularPrice * (1 - ($discountPercent / 100)), 2);
                        }
                        $effectivePrice = $presalePrice;
                    } else {
                        $effectivePrice = $regularPrice;
                    }

                    // Aplicar Descuento de Campaña si está activa
                    $campaignDiscount = 0.0;
                    $hasCampaignDiscount = false;
                    $finalPrice = $effectivePrice;

                    if ($activeCampaign) {
                        $campaignDiscount = $activeCampaign->calculateDiscount($effectivePrice);
                        if ($campaignDiscount > 0) {
                            $hasCampaignDiscount = true;
                            $finalPrice = max(0, $effectivePrice - $campaignDiscount);
                        }
                    }

                    $tickets[] = [
                        'id' => $idx + 1,
                        'name' => $zoneName,
                        'price' => number_format($finalPrice, 2, '.', ''),
                        'effective_price' => number_format($effectivePrice, 2, '.', ''),
                        'regular_price' => number_format($regularPrice, 2, '.', ''),
                        'presale_price' => number_format($presalePrice, 2, '.', ''),
                        'is_presale_active' => $isPresaleActive,
                        'presale_discount' => $discountPercent,
                        'has_campaign' => $hasCampaignDiscount,
                        'campaign_discount' => $campaignDiscount,
                        'campaign_name' => $activeCampaign?->name,
                        'campaign_badge' => $activeCampaign?->badge_text ?: ($activeCampaign ? ('🔥 ' . strtoupper($activeCampaign->name)) : null),
                        'campaign_color' => $activeCampaign?->banner_color ?: '#FF5500',
                        'presale_start_date' => $presaleStart,
                        'presale_end_date' => $presaleEnd,
                        'presale_stock' => $presaleStock,
                        'capacity' => $remainingCapacity,
                        'total_capacity' => $totalCapacityVal,
                        'available' => $isAvailable,
                        'is_digital_disabled' => $isDigitalDisabled,
                        'status_type' => $statusType,
                        'status_badge' => $statusBadge,
                        'status_message' => $statusMessage,
                    ];
                }

                // Propagar estado de disponibilidad (y precio final efectivo) sobre las zonas y subsectores del mapa interactivo
                foreach ($zones as $zIdx => $origZone) {
                    if (!is_array($origZone)) continue;
                    $zId = isset($origZone['id']) ? (string) $origZone['id'] : '';
                    $zNameKey = strtoupper(trim((string) ($origZone['name'] ?? $origZone['capacity_type'] ?? '')));
                    $st = ($zId !== '' && isset($zoneStatusById[$zId])) ? $zoneStatusById[$zId] : ($zoneStatusByName[$zNameKey] ?? null);
                    if ($st) {
                        $zones[$zIdx] = array_merge($zones[$zIdx], $st);
                    }
                    if (!empty($origZone['subsectors']) && is_array($origZone['subsectors'])) {
                        foreach ($origZone['subsectors'] as $sIdx => $sub) {
                            if (!is_array($sub)) continue;
                            $sId = isset($sub['id']) ? (string) $sub['id'] : '';
                            $sNameKey = strtoupper(trim((string) ($sub['name'] ?? '')));
                            $sst = ($sId !== '' && isset($zoneStatusById[$sId])) ? $zoneStatusById[$sId] : ($zoneStatusByName[$sNameKey] ?? null);
                            if ($sst) {
                                $zones[$zIdx]['subsectors'][$sIdx] = array_merge($zones[$zIdx]['subsectors'][$sIdx], $sst);
                            }
                        }
                    }
                }
            } else {
                $tickets = [
                    ['id' => 1, 'name' => 'General Preventa', 'price' => '50.00', 'regular_price' => '50.00', 'presale_price' => '50.00', 'is_presale_active' => false, 'presale_discount' => 0, 'capacity' => 200, 'total_capacity' => 200, 'available' => true],
                    ['id' => 2, 'name' => 'VIP Preferencial', 'price' => '90.00', 'regular_price' => '90.00', 'presale_price' => '90.00', 'is_presale_active' => false, 'presale_discount' => 0, 'capacity' => 100, 'total_capacity' => 100, 'available' => true],
                ];
            }

            // Comprobar si las entradas de cortesía están activadas para los usuarios
            $courtesySettings = is_array($eventModel->courtesy_settings) 
                ? $eventModel->courtesy_settings 
                : (json_decode($eventModel->courtesy_settings ?? '[]', true) ?? []);

            $courtesyForUsers = !empty($courtesySettings['enabled']) && !empty($courtesySettings['for_users']);

            if ($courtesyForUsers) {
                $courtesyStock = isset($courtesySettings['stock']) && $courtesySettings['stock'] !== '' ? (int)$courtesySettings['stock'] : 9999;
                
                // Calcular si hay stock de cortesía disponible
                $courtesySoldCount = 0;
                try {
                    if (class_exists('\App\Models\TicketSale')) {
                        $courtesySoldCount = \App\Models\TicketSale::where('event_id', $eventModel->id)
                            ->where(function($q) {
                                $q->where('payment_method', 'Cortesía')
                                  ->orWhere('payment_method', 'cortesia');
                            })
                            ->sum('quantity');
                    }
                } catch (\Exception $e) {
                    $courtesySoldCount = 0;
                }

                $courtesyRemaining = max(0, $courtesyStock - $courtesySoldCount);
                $isCourtesyAvail = $courtesyRemaining > 0;
                $userMax = isset($courtesySettings['user_max_quantity']) && (int)$courtesySettings['user_max_quantity'] > 0 
                    ? (int)$courtesySettings['user_max_quantity'] 
                    : 2;

                $tickets[] = [
                    'id' => 'courtesy',
                    'name' => $courtesySettings['name'] ?? 'Entrada de Cortesía (Free)',
                    'price' => '0.00',
                    'regular_price' => '0.00',
                    'presale_price' => '0.00',
                    'is_presale_active' => false,
                    'presale_discount' => 0,
                    'is_courtesy' => true,
                    'max_quantity' => $userMax,
                    'capacity' => $courtesyRemaining,
                    'total_capacity' => $courtesyStock,
                    'available' => $isCourtesyAvail,
                ];
            }

            $allSoldOut = !empty($tickets) && collect($tickets)->every(fn($t) => empty($t['available']));

            // Detalles y Descripción
            $details = [];
            if (!empty($eventModel->description)) {
                $lines = preg_split('/\r\n|\r|\n/', trim($eventModel->description));
                foreach ($lines as $line) {
                    $trimmed = trim($line);
                    if (!empty($trimmed)) {
                        $details[] = $trimmed;
                    }
                }
            }

            if (count($details) === 0) {
                $details[] = "Gran espectáculo en vivo: {$eventModel->title}. Vive una experiencia musical y cultural inigualable con sonido de alta fidelidad, efectos visuales y la mejor puesta en escena.";
            }

            // Párrafos complementarios de seguridad y logística
            $details[] = 'Llega con anticipación. Te recomendamos estar en el recinto al menos 45 minutos antes del inicio del evento para un ingreso ágil y seguro.';
            $details[] = 'Presenta tu boleto digital con código QR en tu smartphone o tu entrada física emitida en los puntos de control autorizados.';
            $details[] = 'Conserva tu entrada en buen estado. Prohibido el reingreso una vez validado el acceso en puerta.';

            // Compañía Organizadora
            $company = null;
            if (!empty($eventModel->company_name)) {
                $company = Company::where('name', $eventModel->company_name)->first();
            }
            if (!$company) {
                $company = Company::first();
            }

            $organizerName = $eventModel->company_name ?: ($company ? $company->name : 'PRODUCCIONES VIVE GO S.A.C.');
            $organizerRuc = $company ? ($company->tax_id ?: '20601234567') : '20601234567';

            // Ubicación y Recinto
            $venueName = $eventModel->venue_name ?: 'Recinto Oficial';
            $venueAddress = $eventModel->address ?: 'Dirección Oficial del Evento';
            $mapQuery = urlencode($venueName . ', ' . $venueAddress);
            $mapEmbed = "https://maps.google.com/maps?q={$mapQuery}&t=&z=15&ie=UTF8&iwloc=&output=embed";

            // Etiquetas (Tags)
            $tags = is_array($eventModel->tags) ? $eventModel->tags : (is_string($eventModel->tags) ? json_decode($eventModel->tags, true) : []);
            if (empty($tags)) {
                $tags = [
                    Str::slug($eventModel->category_name ?: 'evento'),
                    'envivo',
                    'concierto',
                    'entradas',
                    'vivego'
                ];
            }

            // Imagen Banner Poster
            $bannerImage = $eventModel->banner_image ?: 'https://images.unsplash.com/photo-1540039155733-5bb30b53aa14?auto=format&fit=crop&w=1600&q=80';

            // Ciudad
            $city = 'Perú';
            if (!empty($eventModel->address)) {
                $parts = explode('-', $eventModel->address);
                if (count($parts) > 1) {
                    $city = trim(end($parts));
                } else {
                    $cityParts = explode(',', $eventModel->address);
                    $city = trim(end($cityParts));
                }
            }

            $event = [
                'id' => $eventModel->id,
                'title' => $eventModel->title,
                'subtitle' => ($eventModel->category_name ?? 'Concierto Oficial') . ' • Organizado por ' . $organizerName,
                'slug' => $eventModel->slug ?: $slug,
                'category' => $eventModel->category_name ?: 'Conciertos',
                'city' => $city,
                'advisory' => 'Apto para todo público',
                'banner_image' => $bannerImage,
                'reference_image' => $eventModel->reference_image,
                'layout_template' => $eventModel->layout_template ?? 'template_1',
                'background_image' => $eventModel->background_image,
                'background_mobile_image' => $eventModel->background_mobile_image,
                'artist_image' => $eventModel->artist_image,
                'dates' => [
                    ['id' => 1, 'date' => $formattedDate, 'time' => $timeDisplay, 'selected' => true],
                ],
                'tickets' => $tickets,
                'venue' => [
                    'name' => $venueName,
                    'address' => $venueAddress,
                    'latitude' => $eventModel->latitude,
                    'longitude' => $eventModel->longitude,
                    'map_embed' => $mapEmbed,
                ],
                'details' => $details,
                'all_sold_out' => $allSoldOut,
                'is_past' => $eventModel->isPast(),
                'active_campaign' => $activeCampaign ? [
                    'id' => $activeCampaign->id,
                    'name' => $activeCampaign->name,
                    'badge_text' => $activeCampaign->badge_text ?: ('🔥 ' . strtoupper($activeCampaign->name)),
                    'banner_color' => $activeCampaign->banner_color ?: '#FF5500',
                    'discount_type' => $activeCampaign->discount_type,
                    'discount_value' => $activeCampaign->discount_value,
                    'end_at' => $activeCampaign->end_at->format('Y-m-d H:i:s'),
                    'end_at_display' => $activeCampaign->end_at->format('d/m/Y h:i A'),
                ] : null,
                'organizer' => [
                    'name' => $organizerName,
                    'ruc' => $organizerRuc,
                    'email' => $company?->email ?: 'contacto@vivego.pe',
                ],
                'tags' => $tags,
                'zones' => $zones,
                'interactive_zones' => (function() use ($zones) {
                    $hasExplicitInteractive = collect($zones)->contains(fn($z) => (!empty($z['is_interactive']) && $z['is_interactive'] !== 'false') || ($z['zone_mode'] ?? '') === 'interactive');
                    $hasExplicitStandard = collect($zones)->contains(fn($z) => (isset($z['is_interactive']) && ($z['is_interactive'] === false || $z['is_interactive'] === 'false')) || ($z['zone_mode'] ?? '') === 'standard');
                    $hasNumberedSeats = collect($zones)->contains(fn($z) => (!empty($z['seats']) && is_array($z['seats']) && count($z['seats']) > 0) || (($z['capacity_type'] ?? '') === 'Butacas Numeradas'));

                    $isInteractive = $hasExplicitInteractive || (!$hasExplicitStandard && $hasNumberedSeats);
                    if (!$isInteractive) {
                        return [];
                    }

                    return array_values(array_filter($zones, function($z) {
                        return !empty($z['points']) && is_array($z['points']) && count($z['points']) >= 3;
                    }));
                })(),
                'has_interactive_zones' => (function() use ($zones) {
                    $hasExplicitInteractive = collect($zones)->contains(fn($z) => (!empty($z['is_interactive']) && $z['is_interactive'] !== 'false') || ($z['zone_mode'] ?? '') === 'interactive');
                    $hasExplicitStandard = collect($zones)->contains(fn($z) => (isset($z['is_interactive']) && ($z['is_interactive'] === false || $z['is_interactive'] === 'false')) || ($z['zone_mode'] ?? '') === 'standard');
                    $hasNumberedSeats = collect($zones)->contains(fn($z) => (!empty($z['seats']) && is_array($z['seats']) && count($z['seats']) > 0) || (($z['capacity_type'] ?? '') === 'Butacas Numeradas'));

                    $isInteractive = $hasExplicitInteractive || (!$hasExplicitStandard && $hasNumberedSeats);
                    if (!$isInteractive) {
                        return false;
                    }

                    $list = array_filter($zones, function($z) {
                        return !empty($z['points']) && is_array($z['points']) && count($z['points']) >= 3;
                    });
                    return !empty($list);
                })(),
            ];

            $izipay = \App\Models\PaymentGateway::getIzipay();

            return view('web.event_detail', compact('event', 'izipay'));
        }

        // Si no existe en la base de datos (fallback para slugs de demostración)
        $demoEvents = [
            'reggaeton-fest-2026' => [
                'title' => 'Reggaeton Fest 2026 – Estadio Nacional',
                'category' => 'Conciertos',
                'city' => 'Lima',
                'banner_image' => 'https://images.unsplash.com/photo-1470225620780-dba8ba36b745?auto=format&fit=crop&w=1600&q=80',
                'venue_name' => 'Estadio Nacional',
                'venue_address' => 'José Díaz s/n, Cercado de Lima',
                'price_vip' => '180.00',
                'price_gen' => '120.00',
                'organizer_name' => 'ENTRETENIMIENTO GLOBAL LATAM S.A.',
                'organizer_ruc' => '20559876543',
                'tags' => ['reggaeton', 'urbano', 'lima', 'estadio', 'concierto', 'vivego'],
            ],
            'cusco-electronic-night-2026' => [
                'title' => 'Cusco Electronic Night – Sacsayhuamán',
                'category' => 'Fiestas & Electrónica',
                'city' => 'Cusco',
                'banner_image' => 'https://images.unsplash.com/photo-1516450360452-9312f5e86fc7?auto=format&fit=crop&w=1600&q=80',
                'venue_name' => 'Explanada Sacsayhuamán',
                'venue_address' => 'Sacsayhuamán, Cusco',
                'price_vip' => '140.00',
                'price_gen' => '85.00',
                'organizer_name' => 'ASOCIACIÓN CULTURAL ARTES UNIDAS ACAU',
                'organizer_ruc' => '20601234567',
                'tags' => ['electronica', 'cusco', 'sacsayhuaman', 'dj', 'rave', 'vivego'],
            ],
            'festival-valles-verdes-arequipa' => [
                'title' => 'Festival Valles Verdes – Arequipa',
                'category' => 'Festivales',
                'city' => 'Arequipa',
                'banner_image' => 'https://images.unsplash.com/photo-1501386761578-eac5c94b800a?auto=format&fit=crop&w=1600&q=80',
                'venue_name' => 'Jardines del Misti',
                'venue_address' => 'Av. Bolognesi 402, Yanahuara, Arequipa',
                'price_vip' => '110.00',
                'price_gen' => '65.00',
                'organizer_name' => 'PRODUCCIONES VIVE GO S.A.C.',
                'organizer_ruc' => '20609876543',
                'tags' => ['festival', 'arequipa', 'musica', 'cultura', 'misti', 'vivego'],
            ],
        ];

        $demo = $demoEvents[$slug] ?? null;
        $title = $demo ? $demo['title'] : ucwords(str_replace('-', ' ', $slug));
        $category = $demo ? $demo['category'] : 'Eventos Especiales';
        $city = $demo ? $demo['city'] : 'Lima, Perú';
        $bannerImg = $demo ? $demo['banner_image'] : 'https://images.unsplash.com/photo-1540039155733-5bb30b53aa14?auto=format&fit=crop&w=1600&q=80';
        $venueName = $demo ? $demo['venue_name'] : 'Recinto Principal Vive Go';
        $venueAddress = $demo ? $demo['venue_address'] : 'Av. Javier Prado Este 4200, Lima';
        $organizerName = $demo ? $demo['organizer_name'] : 'PRODUCCIONES VIVE GO S.A.C.';
        $organizerRuc = $demo ? $demo['organizer_ruc'] : '20601234567';
        $tags = $demo ? $demo['tags'] : ['evento', 'envivo', 'entradas', 'oficial', 'vivego'];

        $event = [
            'title' => $title,
            'subtitle' => 'Entradas oficiales con nominación digital instantánea',
            'slug' => $slug,
            'category' => $category,
            'city' => $city,
            'advisory' => 'Apto para público en general',
            'banner_image' => $bannerImg,
            'dates' => [
                ['id' => 1, 'date' => "Sáb 20 Ago, '26", 'time' => '08:00 PM', 'selected' => true],
                ['id' => 2, 'date' => "Dom 21 Ago, '26", 'time' => '06:00 PM', 'selected' => false],
            ],
            'tickets' => [
                [
                    'id' => 101,
                    'name' => 'General Preferencial',
                    'price' => ($demo ? $demo['price_gen'] : '60.00'),
                    'effective_price' => ($demo ? $demo['price_gen'] : '60.00'),
                    'regular_price' => ($demo ? $demo['price_gen'] : '60.00'),
                    'presale_price' => ($demo ? $demo['price_gen'] : '60.00'),
                    'is_presale_active' => false,
                    'presale_discount' => 0,
                    'has_campaign' => false,
                    'capacity' => 300,
                    'available' => true,
                ],
                [
                    'id' => 102,
                    'name' => 'VIP Platinum Box',
                    'price' => ($demo ? $demo['price_vip'] : '120.00'),
                    'effective_price' => ($demo ? $demo['price_vip'] : '120.00'),
                    'regular_price' => ($demo ? $demo['price_vip'] : '120.00'),
                    'presale_price' => ($demo ? $demo['price_vip'] : '120.00'),
                    'is_presale_active' => false,
                    'presale_discount' => 0,
                    'has_campaign' => false,
                    'capacity' => 100,
                    'available' => true,
                ],
            ],
            'venue' => [
                'name' => $venueName,
                'address' => $venueAddress,
                'map_embed' => 'https://maps.google.com/maps?q=' . urlencode($venueName . ', ' . $venueAddress) . '&t=&z=15&ie=UTF8&iwloc=&output=embed',
            ],
            'details' => [
                "Disfruta de {$title}. Una producción de primer nivel con montaje audiovisual de última generación y los artistas más destacados.",
                'Llega con anticipación. Te recomendamos estar en el recinto al menos 45 minutos antes del inicio de la función para el control de acceso.',
                'Presenta tu boleto digital con código QR en tu smartphone o tu entrada física autorizada para validación en puerta.',
                'Prohibido el ingreso con alimentos, bebidas o elementos punzocortantes. El recinto cuenta con estacionamiento y seguridad privada.',
            ],
            'organizer' => [
                'name' => $organizerName,
                'ruc' => $organizerRuc,
            ],
            'tags' => $tags,
        ];

        $izipay = \App\Models\PaymentGateway::getIzipay();

        return view('web.event_detail', compact('event', 'izipay'));
    }
}
