<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventTicket;
use App\Models\Setting;
use App\Models\Company;
use App\Models\Device;
use App\Models\TicketSale;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\View\View;

class AttendeeController extends Controller
{
    /**
     * Muestra el catálogo de eventos para Control de Acceso & Asistentes.
     */
    public function index(): View
    {
        $settings = Setting::first();
        $organizer = Company::first();

        $adminId = session('admin_id');
        $loggedAdmin = $adminId ? \App\Models\Administrator::find($adminId) : null;

        $eventsQuery = Event::orderBy('event_date', 'desc');
        if ($loggedAdmin && $loggedAdmin->allowed_scope === 'specific') {
            $eventsQuery->whereIn('id', $loggedAdmin->getAllowedEventIds());
        }
        $dbEvents = $eventsQuery->get();
        $events = [];

        foreach ($dbEvents as $ev) {
            $zones = is_array($ev->zones) ? $ev->zones : [];
            $totalCapacity = (int) array_sum(array_column($zones, 'capacity'));
            $ticketsSold = (int) TicketSale::where('event_id', $ev->id)->where('status', '!=', 'upgraded')->where('status', '!=', 'cancelled')->sum('quantity');

            // Total boletos registrados en el sistema (excluyendo boletos anulados por upgrade)
            $ticketsIssued = EventTicket::where('event_id', $ev->id)->where('status', '!=', 'upgraded')->where('status', '!=', 'cancelled')->count();
            
            // Aforo total del evento (capacidad configurada en zonas o boletos)
            $displayAforo = max($totalCapacity, $ticketsIssued, $ticketsSold);

            // Total validados / ingresados
            $checkedInCount = EventTicket::where('event_id', $ev->id)->where('is_used', true)->where('status', '!=', 'upgraded')->where('status', '!=', 'cancelled')->count();
            $pendingCount = max(0, $displayAforo - $checkedInCount);
            $attendanceRate = $displayAforo > 0 ? min(100, round(($checkedInCount / $displayAforo) * 100, 1)) : 0;

            $bannerImg = $ev->banner_image ?: 'https://images.unsplash.com/photo-1540039155733-5bb30b53aa14?auto=format&fit=crop&w=1200&q=80';
            $venueName = $ev->venue_name ?: 'Recinto Principal';

            // Formatear fecha
            $events[] = [
                'id' => $ev->id,
                'title' => $ev->title,
                'category' => $ev->category_name ?? 'Evento ViveGo',
                'date_formatted' => $ev->event_date instanceof \DateTimeInterface 
                    ? $ev->event_date->format('d M, Y') 
                    : (is_string($ev->event_date) ? date('d M, Y', strtotime($ev->event_date)) : 'Fecha por confirmar'),
                'time_formatted' => $ev->event_time ?: '20:00 HRS',
                'venue_name' => $venueName,
                'venue' => $venueName,
                'address' => $ev->address ?: 'Ubicación Oficial',
                'banner_image' => $bannerImg,
                'image' => $bannerImg,
                'sales_type' => $ev->sales_type ?? 'fisica',
                'status' => $ev->status,
                'total_capacity' => $displayAforo,
                'tickets_sold' => $ticketsSold,
                'tickets_issued' => $ticketsIssued,
                'checked_in_count' => $checkedInCount,
                'pending_count' => $pendingCount,
                'attendance_rate' => $attendanceRate,
                'scanner_url' => route('web.attendees.scanner', $ev->id),
                'mobile_scanner_url' => route('web.attendees.mobile_scanner', $ev->id),
            ];
        }

        $globalMetrics = [
            'total_events' => count($events),
            'tickets_issued' => (int) array_sum(array_column($events, 'tickets_issued')),
            'checked_in_count' => (int) array_sum(array_column($events, 'checked_in_count')),
            'pending_count' => (int) array_sum(array_column($events, 'pending_count')),
            'attendance_rate' => array_sum(array_column($events, 'tickets_issued')) > 0 
                ? min(100, round((array_sum(array_column($events, 'checked_in_count')) / max(1, array_sum(array_column($events, 'tickets_issued')))) * 100, 1)) 
                : 0,
        ];

        return view('web.attendees', compact('events', 'globalMetrics', 'settings', 'organizer'));
    }

    /**
     * Muestra la interfaz de Scanner QR y Control de Acceso en Vivo para un evento específico.
     */
    public function scanner(Event $event): View
    {
        $adminId = session('admin_id');
        $loggedAdmin = $adminId ? \App\Models\Administrator::find($adminId) : null;
        if ($loggedAdmin && !$loggedAdmin->canAccessEvent($event->id)) {
            return redirect()->route('web.attendees')->with('error', 'No tienes permisos para acceder a este evento.');
        }

        $settings = Setting::first();
        $organizer = Company::first();

        // Asegurar que si hay ventas previas en ticket_sales pero no en event_tickets, se sincronicen
        $this->syncLegacySalesTickets($event);

        $metrics = $this->getAttendanceMetrics($event->id);
        $zonesAttendance = $this->getZonesAttendance($event);

        // Historial reciente de ingresos (asistieron)
        $recentCheckins = EventTicket::where('event_id', $event->id)
            ->where('is_used', true)
            ->where('status', '!=', 'upgraded')
            ->where('status', '!=', 'cancelled')
            ->orderBy('checked_in_at', 'desc')
            ->take(100)
            ->get();

        // Boletos emitidos que aún no han ingresado (no asistieron / pendientes)
        $pendingTickets = EventTicket::where('event_id', $event->id)
            ->where(function ($q) {
                $q->where('is_used', false)->orWhereNull('is_used');
            })
            ->where('status', '!=', 'upgraded')
            ->where('status', '!=', 'cancelled')
            ->orderBy('id', 'desc')
            ->take(200)
            ->get();

        return view('web.attendees_scanner', compact('event', 'metrics', 'recentCheckins', 'pendingTickets', 'zonesAttendance', 'settings', 'organizer'));
    }

    /**
     * Valida un código QR o código de boleto escaneado en tiempo real.
     */
    public function verifyQr(Request $request, Event $event): JsonResponse
    {
        $rawInput = trim((string) $request->input('qr_payload', ''));
        $deviceName = trim((string) $request->input('device_name', ''));

        // 0. Identificar el perfil de scanner que está realizando la validación
        $activeDevice = null;
        $scannerSession = session("scanner_device_{$event->id}");
        if ($scannerSession && !empty($scannerSession['id'])) {
            $activeDevice = Device::find($scannerSession['id']);
        }

        $pinInput = trim((string) $request->input('device_pin', ''));
        if (!$activeDevice && !empty($pinInput)) {
            $activeDevice = Device::where('access_pin', $pinInput)->first();
        }

        if ($activeDevice) {
            $deviceName = $activeDevice->name;
            $activeDevice->increment('scans_count');
            $activeDevice->update([
                'last_scanned_at' => now(),
                'last_activity_at' => now(),
            ]);
        } elseif (empty($deviceName)) {
            $deviceName = 'Control Puerta Principal';
        }

        if (empty($rawInput)) {
            $this->recordScanLog($event->id, [
                'id' => 'LOG_' . uniqid(),
                'timestamp' => now()->toDateTimeString(),
                'time_formatted' => now()->format('h:i:s A'),
                'date_formatted' => now()->format('d/m/Y'),
                'device_name' => $deviceName,
                'status' => 'invalid',
                'status_label' => 'Código Vacío',
                'badge_class' => 'badge-red',
                'ticket_code' => 'CÓDIGO VACÍO',
                'validation_hash' => '-',
                'buyer_name' => 'No detectado',
                'buyer_dni' => '-',
                'zone_name' => '-',
                'unit_price' => '-',
                'ticket_type' => '-',
                'message' => 'Intento de lectura con código QR vacío o ilegible',
            ]);

            return response()->json([
                'success' => false,
                'status' => 'invalid',
                'title' => '❌ ¡CÓDIGO NO DETECTADO!',
                'message' => 'No se pudo leer ningún código QR válido.',
                'raw_input' => '',
            ], 404);
        }

        // 1. Intentar resolver el boleto para este evento de forma determinística
        $ticket = $this->resolveTicketFromInput($rawInput, $event);

        // 2. Si no se encuentra en este evento, verificar si pertenece a otro evento del sistema
        if (!$ticket) {
            $otherTicket = $this->resolveTicketFromInput($rawInput, null);
            if ($otherTicket && $otherTicket->event_id !== $event->id) {
                $otherEvent = Event::find($otherTicket->event_id);
                $otherDate = '';
                if ($otherEvent && !empty($otherEvent->event_date)) {
                    $otherDate = $otherEvent->event_date instanceof \DateTimeInterface 
                        ? $otherEvent->event_date->format('d/m/Y') 
                        : (is_string($otherEvent->event_date) ? substr($otherEvent->event_date, 0, 10) : '');
                }
                $otherHash = $otherTicket->validation_hash ?: ('VG' . strtoupper(substr(md5($otherTicket->id), 0, 8)));
                $this->recordScanLog($event->id, [
                    'id' => 'LOG_' . uniqid(),
                    'timestamp' => now()->toDateTimeString(),
                    'time_formatted' => now()->format('h:i:s A'),
                    'date_formatted' => now()->format('d/m/Y'),
                    'device_name' => $deviceName,
                    'status' => 'wrong_event',
                    'status_label' => 'Otro Evento',
                    'badge_class' => 'badge-blue',
                    'ticket_code' => $otherTicket->ticket_code,
                    'validation_hash' => $otherHash,
                    'buyer_name' => $otherTicket->buyer_name ?: 'Desconocido',
                    'buyer_dni' => $otherTicket->buyer_dni ?: '-',
                    'zone_name' => $otherTicket->zone_name ?: '-',
                    'unit_price' => '-',
                    'ticket_type' => $otherTicket->ticket_type ?? 'digital',
                    'message' => "Boleto pertenece al evento: \"{$otherEvent?->title}\"",
                ]);

                return response()->json([
                    'success' => false,
                    'status' => 'wrong_event',
                    'title' => '⚠️ ¡BOLETO CORRESPONDE A OTRO EVENTO!',
                    'message' => "Este boleto es auténtico pero pertenece al evento: \"{$otherEvent?->title}\"" . ($otherDate ? " (Fecha: {$otherDate})" : "") . ". No corresponde al evento actual.",
                    'ticket' => [
                        'ticket_code' => $otherTicket->ticket_code,
                        'buyer_name' => $otherTicket->buyer_name,
                        'zone_name' => $otherTicket->zone_name,
                        'event_name' => $otherEvent?->title,
                    ],
                ], 422);
            }

            $this->recordScanLog($event->id, [
                'id' => 'LOG_' . uniqid(),
                'timestamp' => now()->toDateTimeString(),
                'time_formatted' => now()->format('h:i:s A'),
                'date_formatted' => now()->format('d/m/Y'),
                'device_name' => $deviceName,
                'status' => 'invalid',
                'status_label' => 'Código Inválido',
                'badge_class' => 'badge-red',
                'ticket_code' => substr($rawInput, 0, 40),
                'validation_hash' => '-',
                'buyer_name' => 'No encontrado',
                'buyer_dni' => '-',
                'zone_name' => '-',
                'unit_price' => '-',
                'ticket_type' => '-',
                'message' => 'Código no emitido en el sistema',
            ]);

            return response()->json([
                'success' => false,
                'status' => 'invalid',
                'title' => '❌ ¡BOLETO NO ENCONTRADO O INVÁLIDO!',
                'message' => 'El código QR o hash escaneado no corresponde a ningún boleto emitido en el sistema.',
                'raw_input' => $rawInput,
            ], 404);
        }

        // 3. Comprobar si el boleto fue ANULADO / INVALIDADO por Upgrade a zona superior
        $isTicketUpgraded = ($ticket->status === 'upgraded') 
            || ($ticket->ticketSale && $ticket->ticketSale->status === 'upgraded');

        if ($isTicketUpgraded) {
            $upgradedToSale = $ticket->ticketSale?->upgradedTo;
            $newZone = $upgradedToSale ? $upgradedToSale->zone_name : 'una zona superior';

            $this->recordScanLog($event->id, [
                'id' => 'LOG_' . uniqid(),
                'timestamp' => now()->toDateTimeString(),
                'time_formatted' => now()->format('h:i:s A'),
                'date_formatted' => now()->format('d/m/Y'),
                'device_name' => $deviceName,
                'status' => 'upgraded_void',
                'status_label' => 'Anulado por Upgrade',
                'badge_class' => 'badge-purple',
                'ticket_code' => $ticket->ticket_code,
                'validation_hash' => $ticket->validation_hash ?: ('VG' . strtoupper(substr(md5($ticket->id), 0, 8))),
                'buyer_name' => $ticket->buyer_name ?: 'Asistente',
                'buyer_dni' => $ticket->buyer_dni ?: '-',
                'zone_name' => $ticket->zone_name ?: '-',
                'unit_price' => 'S/ ' . number_format($ticket->unit_price, 2),
                'ticket_type' => $ticket->ticket_type,
                'message' => "Boleto anulado por mejora (upgrade) a {$newZone}",
            ]);

            return response()->json([
                'success' => false,
                'status' => 'upgraded_void',
                'title' => '🚫 ¡BOLETO ANULADO POR MEJORA DE ZONA!',
                'message' => "Este boleto para la zona {$ticket->zone_name} fue ANULADO porque el usuario realizó una mejora (upgrade) a la zona {$newZone}. Por favor solicite al asistente el nuevo boleto emitido.",
                'ticket' => [
                    'id' => $ticket->id,
                    'ticket_code' => $ticket->ticket_code,
                    'zone_name' => $ticket->zone_name,
                    'new_zone' => $newZone,
                    'buyer_name' => $ticket->buyer_name,
                    'buyer_dni' => $ticket->buyer_dni,
                    'status' => 'upgraded',
                ],
            ], 422);
        }

        // 4. Si ya fue utilizado: BOLETO YA USADO / ACCESO DENEGADO
        if ($ticket->is_used) {
            $usedTime = $ticket->checked_in_at ? $ticket->checked_in_at->format('d/m/Y h:i:s A') : 'Hora desconocida';
            $usedDoor = $ticket->scanned_by ?: 'Control de Puerta';
            $usedHash = $ticket->validation_hash ?: ('VG' . strtoupper(substr(md5($ticket->id), 0, 8)));

            $this->recordScanLog($event->id, [
                'id' => 'LOG_' . uniqid(),
                'timestamp' => now()->toDateTimeString(),
                'time_formatted' => now()->format('h:i:s A'),
                'date_formatted' => now()->format('d/m/Y'),
                'device_name' => $deviceName,
                'status' => 'already_used',
                'status_label' => 'Ya Usado (Duplicado)',
                'badge_class' => 'badge-orange',
                'ticket_code' => $ticket->ticket_code,
                'validation_hash' => $usedHash,
                'buyer_name' => $ticket->buyer_name ?: 'Asistente',
                'buyer_dni' => $ticket->buyer_dni ?: '-',
                'zone_name' => $ticket->zone_name ?: '-',
                'unit_price' => 'S/ ' . number_format($ticket->unit_price, 2),
                'ticket_type' => $ticket->ticket_type,
                'message' => "Ya validado previamente el {$usedTime} en {$usedDoor}",
            ]);

            return response()->json([
                'success' => false,
                'status' => 'already_used',
                'title' => '🚫 ¡ACCESO DENEGADO! BOLETO YA UTILIZADO',
                'message' => "Este boleto ya fue validado e ingresó el {$usedTime} en {$usedDoor}.",
                'ticket' => [
                    'id' => $ticket->id,
                    'ticket_code' => $ticket->ticket_code,
                    'validation_hash' => $usedHash,
                    'zone_name' => $ticket->zone_name,
                    'unit_price' => 'S/ ' . number_format($ticket->unit_price, 2),
                    'buyer_name' => $ticket->buyer_name,
                    'buyer_dni' => $ticket->buyer_dni,
                    'checked_in_at' => $usedTime,
                    'scanned_by' => $usedDoor,
                ],
            ], 409);
        }

        // 5. Concurrencia atómica entre múltiples scanners/dispositivos: Bloquear y actualizar en transacción
        $wasAlreadyUsed = false;
        \Illuminate\Support\Facades\DB::transaction(function () use ($ticket, $deviceName, &$wasAlreadyUsed) {
            $freshTicket = EventTicket::where('id', $ticket->id)->lockForUpdate()->first();
            if (!$freshTicket || $freshTicket->is_used) {
                $wasAlreadyUsed = true;
                if ($freshTicket) {
                    $ticket->is_used = true;
                    $ticket->checked_in_at = $freshTicket->checked_in_at;
                    $ticket->scanned_by = $freshTicket->scanned_by;
                }
                return;
            }

            $freshTicket->is_used = true;
            $freshTicket->checked_in_at = now();
            $freshTicket->scanned_by = $deviceName;
            $freshTicket->save();

            $ticket->is_used = true;
            $ticket->checked_in_at = $freshTicket->checked_in_at;
            $ticket->scanned_by = $freshTicket->scanned_by;
        });

        if ($wasAlreadyUsed) {
            $usedTime = $ticket->checked_in_at ? $ticket->checked_in_at->format('d/m/Y h:i:s A') : 'Hora desconocida';
            $usedDoor = $ticket->scanned_by ?: 'Control de Puerta';
            $usedHash = $ticket->validation_hash ?: ('VG' . strtoupper(substr(md5($ticket->id), 0, 8)));

            $this->recordScanLog($event->id, [
                'id' => 'LOG_' . uniqid(),
                'timestamp' => now()->toDateTimeString(),
                'time_formatted' => now()->format('h:i:s A'),
                'date_formatted' => now()->format('d/m/Y'),
                'device_name' => $deviceName,
                'status' => 'already_used',
                'status_label' => 'Ya Usado (Duplicado)',
                'badge_class' => 'badge-orange',
                'ticket_code' => $ticket->ticket_code,
                'validation_hash' => $usedHash,
                'buyer_name' => $ticket->buyer_name ?: 'Asistente',
                'buyer_dni' => $ticket->buyer_dni ?: '-',
                'zone_name' => $ticket->zone_name ?: '-',
                'unit_price' => 'S/ ' . number_format($ticket->unit_price, 2),
                'ticket_type' => $ticket->ticket_type,
                'message' => "Ya validado previamente el {$usedTime} en {$usedDoor}",
            ]);

            return response()->json([
                'success' => false,
                'status' => 'already_used',
                'title' => '🚫 ¡ACCESO DENEGADO! BOLETO YA UTILIZADO',
                'message' => "Este boleto ya fue validado e ingresó el {$usedTime} en {$usedDoor}.",
                'ticket' => [
                    'id' => $ticket->id,
                    'ticket_code' => $ticket->ticket_code,
                    'validation_hash' => $usedHash,
                    'zone_name' => $ticket->zone_name,
                    'unit_price' => 'S/ ' . number_format($ticket->unit_price, 2),
                    'buyer_name' => $ticket->buyer_name,
                    'buyer_dni' => $ticket->buyer_dni,
                    'checked_in_at' => $usedTime,
                    'scanned_by' => $usedDoor,
                ],
            ], 409);
        }

        $hashVal = $ticket->validation_hash ?: ('VG' . strtoupper(substr(md5($ticket->id), 0, 8)));

        $this->recordScanLog($event->id, [
            'id' => 'LOG_' . uniqid(),
            'timestamp' => $ticket->checked_in_at->toDateTimeString(),
            'time_formatted' => $ticket->checked_in_at->format('h:i:s A'),
            'date_formatted' => $ticket->checked_in_at->format('d/m/Y'),
            'device_name' => $deviceName,
            'status' => 'granted',
            'status_label' => 'Acceso Permitido',
            'badge_class' => 'badge-green',
            'ticket_code' => $ticket->ticket_code,
            'validation_hash' => $hashVal,
            'buyer_name' => $ticket->buyer_name ?: 'Asistente',
            'buyer_dni' => $ticket->buyer_dni ?: '-',
            'zone_name' => $ticket->zone_name ?: '-',
            'unit_price' => 'S/ ' . number_format($ticket->unit_price, 2),
            'ticket_type' => $ticket->ticket_type,
            'message' => 'Ingreso validado correctamente',
        ]);

        // Recalcular métricas en vivo (excluyendo upgrades)
        $metrics = $this->getAttendanceMetrics($event->id);
        $zonesAttendance = $this->getZonesAttendance($event);

        return response()->json([
            'success' => true,
            'status' => 'granted',
            'title' => '✅ ¡ACCESO PERMITIDO! BIENVENIDO',
            'message' => "Boleto válido verificado con éxito para la zona {$ticket->zone_name}.",
            'ticket' => [
                'id' => $ticket->id,
                'ticket_code' => $ticket->ticket_code,
                'validation_hash' => $hashVal,
                'zone_name' => $ticket->zone_name,
                'unit_price' => 'S/ ' . number_format($ticket->unit_price, 2),
                'buyer_name' => $ticket->buyer_name,
                'buyer_dni' => $ticket->buyer_dni,
                'checked_in_at' => $ticket->checked_in_at->format('h:i:s A'),
                'checked_in_date' => $ticket->checked_in_at->format('d/m/Y'),
                'scanned_by' => $ticket->scanned_by,
                'ticket_type' => $ticket->ticket_type,
                'is_digital' => in_array($ticket->ticket_type, ['digital', 'cortesia_digital']),
            ],
            'metrics' => $metrics,
            'zones' => $zonesAttendance,
        ]);
    }

    /**
     * Anula o elimina el escaneo de un boleto para permitir probarlo o re-escanearlo.
     */
    public function resetCheckin(Request $request, $event, $ticket): JsonResponse
    {
        $adminId = session('admin_id');
        $loggedAdmin = $adminId ? \App\Models\Administrator::find($adminId) : null;
        if ($loggedAdmin && !$loggedAdmin->canDelete()) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes permisos para anular escaneos de asistencia.',
            ], 403);
        }

        $eventObj = $event instanceof Event ? $event : Event::find($event);
        $ticketObj = $ticket instanceof EventTicket ? $ticket : (EventTicket::find($ticket) ?: EventTicket::where('ticket_code', $ticket)->orWhere('validation_hash', $ticket)->first());

        if (!$ticketObj) {
            return response()->json([
                'success' => false,
                'message' => 'No se encontró el registro del boleto a anular.',
            ], 404);
        }

        $ticketObj->is_used = false;
        $ticketObj->checked_in_at = null;
        $ticketObj->scanned_by = null;
        $ticketObj->save();

        $targetEventId = $eventObj ? $eventObj->id : $ticketObj->event_id;

        // Recalcular métricas en vivo
        $metrics = $this->getAttendanceMetrics($targetEventId);
        $targetEvent = Event::find($targetEventId);
        $zonesAttendance = $targetEvent ? $this->getZonesAttendance($targetEvent) : [];

        return response()->json([
            'success' => true,
            'message' => "El ingreso del boleto {$ticketObj->ticket_code} fue anulado correctamente. Ya puede volver a ser escaneado.",
            'ticket_id' => $ticketObj->id,
            'ticket' => [
                'id' => $ticketObj->id,
                'ticket_code' => $ticketObj->ticket_code,
                'validation_hash' => $ticketObj->validation_hash ?: ('VG' . strtoupper(substr(md5($ticketObj->id), 0, 8))),
                'zone_name' => $ticketObj->zone_name,
                'buyer_name' => $ticketObj->buyer_name,
                'buyer_dni' => $ticketObj->buyer_dni,
                'created_at_formatted' => $ticketObj->created_at ? $ticketObj->created_at->format('d/m/Y h:i A') : 'Hoy',
                'ticket_type' => $ticketObj->ticket_type,
                'is_digital' => in_array($ticketObj->ticket_type, ['digital', 'cortesia_digital']),
            ],
            'metrics' => $metrics,
            'zones' => $zonesAttendance,
        ]);
    }

    /**
     * Muestra la interfaz exclusiva para escaneo móvil optimizada para celulares.
     */
    public function mobileScanner(Event $event): View
    {
        $adminId = session('admin_id');
        $loggedAdmin = $adminId ? \App\Models\Administrator::find($adminId) : null;
        if ($loggedAdmin && !$loggedAdmin->canAccessEvent($event->id)) {
            return redirect()->route('web.attendees')->with('error', 'No tienes permisos para acceder a este evento.');
        }

        $settings = Setting::first();
        $organizer = Company::first();

        $this->syncLegacySalesTickets($event);

        $metrics = $this->getAttendanceMetrics($event->id);

        $recentCheckins = EventTicket::where('event_id', $event->id)
            ->where('is_used', true)
            ->where('status', '!=', 'upgraded')
            ->where('status', '!=', 'cancelled')
            ->orderBy('checked_in_at', 'desc')
            ->take(15)
            ->get();

        $scannerSession = session("scanner_device_{$event->id}");
        $activeProfile = null;
        if ($scannerSession && !empty($scannerSession['id'])) {
            $activeProfile = Device::find($scannerSession['id']);
            if ($activeProfile && ($activeProfile->status !== 'active' || !$activeProfile->hasAccessToEvent($event->id))) {
                session()->forget("scanner_device_{$event->id}");
                $activeProfile = null;
            }
        }

        return view('web.attendees_mobile_scanner', compact('event', 'metrics', 'recentCheckins', 'settings', 'organizer', 'activeProfile'));
    }

    /**
     * Endpoint de sincronización en vivo para el panel de control de acceso.
     */
    public function checkinsFeed(Request $request, Event $event): JsonResponse
    {
        $newCheckins = EventTicket::where('event_id', $event->id)
            ->where('is_used', true)
            ->where('status', '!=', 'upgraded')
            ->where('status', '!=', 'cancelled')
            ->orderBy('checked_in_at', 'desc')
            ->take(50)
            ->get()
            ->map(function ($ticket) {
                $hash = $ticket->validation_hash ?: ('VG' . strtoupper(substr(md5($ticket->id), 0, 8)));
                return [
                    'id' => $ticket->id,
                    'ticket_code' => $ticket->ticket_code,
                    'validation_hash' => $hash,
                    'zone_name' => $ticket->zone_name,
                    'buyer_name' => $ticket->buyer_name,
                    'buyer_dni' => $ticket->buyer_dni,
                    'checked_in_at' => $ticket->checked_in_at ? $ticket->checked_in_at->format('h:i:s A') : '',
                    'checked_in_date' => $ticket->checked_in_at ? $ticket->checked_in_at->format('d/m/Y') : '',
                    'scanned_by' => $ticket->scanned_by ?: 'Móvil Scanner',
                    'ticket_type' => $ticket->ticket_type,
                    'is_digital' => in_array($ticket->ticket_type, ['digital', 'cortesia_digital']),
                ];
            });

        $metrics = $this->getAttendanceMetrics($event->id);
        $zonesAttendance = $this->getZonesAttendance($event);

        $activeCheckinIds = EventTicket::where('event_id', $event->id)
            ->where('is_used', true)
            ->where('status', '!=', 'upgraded')
            ->where('status', '!=', 'cancelled')
            ->pluck('id')
            ->toArray();

        // Boletos que no asistieron / pendientes de ingresar
        $pendingTickets = EventTicket::where('event_id', $event->id)
            ->where(function ($q) {
                $q->where('is_used', false)->orWhereNull('is_used');
            })
            ->where('status', '!=', 'upgraded')
            ->where('status', '!=', 'cancelled')
            ->orderBy('id', 'desc')
            ->take(100)
            ->get()
            ->map(function ($ticket) {
                $hash = $ticket->validation_hash ?: ('VG' . strtoupper(substr(md5($ticket->id), 0, 8)));
                return [
                    'id' => $ticket->id,
                    'ticket_code' => $ticket->ticket_code,
                    'validation_hash' => $hash,
                    'zone_name' => $ticket->zone_name,
                    'buyer_name' => $ticket->buyer_name,
                    'buyer_dni' => $ticket->buyer_dni,
                    'created_at_formatted' => $ticket->created_at ? $ticket->created_at->format('d/m/Y h:i A') : '',
                    'ticket_type' => $ticket->ticket_type,
                    'is_digital' => in_array($ticket->ticket_type, ['digital', 'cortesia_digital']),
                ];
            });

        $activePendingIds = EventTicket::where('event_id', $event->id)
            ->where(function ($q) {
                $q->where('is_used', false)->orWhereNull('is_used');
            })
            ->where('status', '!=', 'upgraded')
            ->where('status', '!=', 'cancelled')
            ->pluck('id')
            ->toArray();

        return response()->json([
            'success' => true,
            'new_checkins' => $newCheckins,
            'active_checkin_ids' => $activeCheckinIds,
            'pending_tickets' => $pendingTickets,
            'active_pending_ids' => $activePendingIds,
            'metrics' => $metrics,
            'zones' => $zonesAttendance,
        ]);
    }

    /**
     * Calcula métricas globales de asistencia separando boletos digitales y físicos.
     */
    private function getAttendanceMetrics(int $eventId): array
    {
        $event = Event::find($eventId);
        $zones = $event && is_array($event->zones) ? $event->zones : [];
        $totalCapacity = (int) array_sum(array_column($zones, 'capacity'));
        $ticketsSold = (int) TicketSale::where('event_id', $eventId)->where('status', '!=', 'upgraded')->where('status', '!=', 'cancelled')->sum('quantity');

        $stats = EventTicket::where('event_id', $eventId)
            ->where('status', '!=', 'upgraded')
            ->where('status', '!=', 'cancelled')
            ->selectRaw("
                count(id) as total,
                coalesce(sum(case when is_used = 1 then 1 else 0 end), 0) as checked_in,
                coalesce(sum(case when ticket_type in ('digital', 'cortesia_digital') then 1 else 0 end), 0) as digital_total,
                coalesce(sum(case when ticket_type in ('digital', 'cortesia_digital') and is_used = 1 then 1 else 0 end), 0) as digital_checked,
                coalesce(sum(case when ticket_type in ('fisica', 'cortesia') then 1 else 0 end), 0) as physical_total,
                coalesce(sum(case when ticket_type in ('fisica', 'cortesia') and is_used = 1 then 1 else 0 end), 0) as physical_checked
            ")
            ->first();

        $ticketsIssued = (int) ($stats->total ?? 0);
        $totalAforo = max($totalCapacity, $ticketsIssued, $ticketsSold);
        $checkedInCount = (int) ($stats->checked_in ?? 0);
        $pendingCount = max(0, $totalAforo - $checkedInCount);
        $attendanceRate = $totalAforo > 0 ? min(100, round(($checkedInCount / $totalAforo) * 100, 1)) : 0;

        $digitalIssued = (int) ($stats->digital_total ?? 0);
        $digitalChecked = (int) ($stats->digital_checked ?? 0);
        $digitalPending = max(0, $digitalIssued - $digitalChecked);
        $digitalRate = $digitalIssued > 0 ? min(100, round(($digitalChecked / $digitalIssued) * 100, 1)) : 0;

        $physicalIssued = (int) ($stats->physical_total ?? 0);
        $physicalChecked = (int) ($stats->physical_checked ?? 0);
        $physicalPending = max(0, $physicalIssued - $physicalChecked);
        $physicalRate = $physicalIssued > 0 ? min(100, round(($physicalChecked / $physicalIssued) * 100, 1)) : 0;

        return [
            'total_capacity' => $totalAforo,
            'tickets_issued' => $ticketsIssued,
            'checked_in_count' => $checkedInCount,
            'pending_count' => $pendingCount,
            'attendance_rate' => $attendanceRate,
            'digital_issued' => $digitalIssued,
            'digital_checked' => $digitalChecked,
            'digital_pending' => $digitalPending,
            'digital_rate' => $digitalRate,
            'physical_issued' => $physicalIssued,
            'physical_checked' => $physicalChecked,
            'physical_pending' => $physicalPending,
            'physical_rate' => $physicalRate,
        ];
    }

    /**
     * Calcula métricas de asistencia por zona con desglose digital y físico.
     */
    private function getZonesAttendance(Event $event): array
    {
        $statsByZone = EventTicket::where('event_id', $event->id)
            ->where('status', '!=', 'upgraded')
            ->where('status', '!=', 'cancelled')
            ->selectRaw("
                zone_name,
                count(id) as total,
                coalesce(sum(case when is_used = 1 then 1 else 0 end), 0) as checked_in,
                coalesce(sum(case when ticket_type in ('digital', 'cortesia_digital') then 1 else 0 end), 0) as digital_total,
                coalesce(sum(case when ticket_type in ('digital', 'cortesia_digital') and is_used = 1 then 1 else 0 end), 0) as digital_checked,
                coalesce(sum(case when ticket_type in ('fisica', 'cortesia') then 1 else 0 end), 0) as physical_total,
                coalesce(sum(case when ticket_type in ('fisica', 'cortesia') and is_used = 1 then 1 else 0 end), 0) as physical_checked
            ")
            ->groupBy('zone_name')
            ->get()
            ->keyBy('zone_name');

        $splitSettings = is_array($event->quota_split_settings) 
            ? $event->quota_split_settings 
            : (json_decode($event->quota_split_settings ?? '[]', true) ?: []);
        $splitZones = !empty($splitSettings['zones']) && is_array($splitSettings['zones']) ? $splitSettings['zones'] : [];
        $splitMap = [];
        foreach ($splitZones as $sz) {
            if (!empty($sz['name'])) {
                $cleanSzName = strtoupper(trim(preg_replace('/\s*\([^)]+\)/', '', $sz['name'])));
                $splitMap[$cleanSzName] = $sz;
            }
        }

        $rawZones = is_array($event->zones) ? $event->zones : [];
        $zones = !empty($rawZones) ? \App\Models\Event::expandZonesWithSubsectors($rawZones, false) : [];
        $zonesAttendance = [];

        foreach ($zones as $z) {
            $zName = $z['name'] ?? 'General';
            $cleanBase = strtoupper(trim(preg_replace('/\s*\([^)]+\)/', '', $zName)));
            $zCap = (int) ($z['capacity'] ?? 0);
            $sz = $splitMap[$cleanBase] ?? null;

            $st = $statsByZone->get($zName);
            $zIssued = $st ? (int) $st->total : 0;
            $displayZoneTotal = max($zCap, $zIssued);
            $zChecked = $st ? (int) $st->checked_in : 0;
            $zRate = $displayZoneTotal > 0 ? round(($zChecked / $displayZoneTotal) * 100, 1) : 0;

            $zDigitalChecked = $st ? (int) $st->digital_checked : 0;
            $zPhysicalChecked = $st ? (int) $st->physical_checked : 0;

            if ($sz && isset($sz['physical']) && isset($sz['virtual'])) {
                $zPhysicalIssued = (int) $sz['physical'];
                $zDigitalIssued = (int) $sz['virtual'];
            } else {
                $zDigitalIssued = $st ? (int) $st->digital_total : 0;
                $zPhysicalIssued = $st ? (int) $st->physical_total : 0;
                if ($zDigitalIssued === 0 && $zPhysicalIssued === 0) {
                    $zPhysicalIssued = $displayZoneTotal;
                }
            }

            $zonesAttendance[] = [
                'name' => $zName,
                'price' => $z['price'] ?? 0,
                'capacity' => $displayZoneTotal,
                'issued' => $displayZoneTotal,
                'tickets_count' => $zIssued,
                'checked_in' => $zChecked,
                'pending' => max(0, $displayZoneTotal - $zChecked),
                'rate' => $zRate,
                'digital_issued' => $zDigitalIssued,
                'digital_checked' => $zDigitalChecked,
                'digital_pending' => max(0, $zDigitalIssued - $zDigitalChecked),
                'physical_issued' => $zPhysicalIssued,
                'physical_checked' => $zPhysicalChecked,
                'physical_pending' => max(0, $zPhysicalIssued - $zPhysicalChecked),
            ];
        }

        return $zonesAttendance;
    }

    /**
     * Resuelve un boleto a partir de cualquier formato de código QR, hash, token o código alfanumérico.
     * Garantiza resolución determinística para prevenir que un mismo código consuma múltiples boletos.
     */
    private function resolveTicketFromInput(string $rawInput, ?Event $event = null): ?EventTicket
    {
        $raw = trim($rawInput);
        if (empty($raw)) return null;

        $targetEventId = $event ? $event->id : null;

        // 1. Extraer tokens si el QR viene con formato segmentado '|'
        $receiptNo = null;
        $extractedEventId = null;
        $hasTickIdx = false;
        $tickIdx = 1;
        $foundHash = null;
        $buyerDni = null;
        $ticketCode = null;

        if (str_contains($raw, '|')) {
            $parts = explode('|', $raw);
            foreach ($parts as $p) {
                $pTrim = trim($p);
                if (str_starts_with($pTrim, 'REC-') || preg_match('/^REC\d+/i', $pTrim)) {
                    $receiptNo = $pTrim;
                } elseif (str_starts_with($pTrim, 'EVT-')) {
                    $extractedEventId = (int) substr($pTrim, 4);
                } elseif (str_starts_with($pTrim, 'DNI-')) {
                    $buyerDni = substr($pTrim, 4);
                } elseif (str_starts_with($pTrim, 'TICK-')) {
                    $tickIdx = (int) preg_replace('/[^0-9]/', '', $pTrim) ?: 1;
                    $hasTickIdx = true;
                } elseif (str_starts_with($pTrim, 'TK-') || str_starts_with($pTrim, 'N°') || str_starts_with($pTrim, 'Nº')) {
                    $ticketCode = $pTrim;
                } elseif (str_starts_with($pTrim, 'HASH-')) {
                    $foundHash = substr($pTrim, 5);
                } elseif (str_starts_with($pTrim, 'VG') && strlen($pTrim) >= 6) {
                    $foundHash = $pTrim;
                }
            }
        }

        // Si se extrajo un ID de evento del QR y no teníamos evento base
        $effectiveEventId = $targetEventId ?: $extractedEventId;

        // Base query para boletos
        $ticketQuery = EventTicket::query();
        if ($effectiveEventId) {
            $ticketQuery->where('event_id', $effectiveEventId);
        }

        // 2. Coincidencia directa o por Hash/Token exacto (priorizando si ya fue usado para bloquearlo inmediatamente)
        if ($foundHash || $ticketCode || !str_contains($raw, '|')) {
            $ticket = (clone $ticketQuery)->where(function ($q) use ($raw, $foundHash, $ticketCode) {
                $q->where('qr_payload', $raw);
                if ($foundHash) {
                    $q->orWhere('validation_hash', $foundHash)
                      ->orWhere('validation_hash', 'LIKE', "%{$foundHash}%");
                }
                if ($ticketCode) {
                    $q->orWhere('ticket_code', $ticketCode);
                }
                if (!str_contains($raw, '|')) {
                    $q->orWhere('ticket_code', $raw)
                      ->orWhere('validation_hash', $raw);
                }
            })
            ->orderByDesc('is_used') // Priorizar boleto usado si existe copia, para activar ya_usado
            ->orderBy('id', 'asc')
            ->first();

            if ($ticket) return $ticket;
        }

        // 3. Si empieza con VGENC: (ej: VGENC:657A9D... o VGENC:VG89AB12)
        if (str_starts_with($raw, 'VGENC:')) {
            $token = substr($raw, 6);
            $ticket = (clone $ticketQuery)->where(function ($q) use ($token, $raw) {
                $q->where('qr_payload', $raw)
                  ->orWhere('qr_payload', 'LIKE', "%{$token}%")
                  ->orWhere('validation_hash', $token)
                  ->orWhere('validation_hash', 'LIKE', "%{$token}%");
            })
            ->orderByDesc('is_used')
            ->orderBy('id', 'asc')
            ->first();

            if ($ticket) return $ticket;
        }

        // 4. Búsqueda por Hash extraído en EventTicket
        if ($foundHash) {
            $ticket = (clone $ticketQuery)->where(function ($q) use ($foundHash) {
                $q->where('validation_hash', $foundHash)
                  ->orWhere('validation_hash', 'LIKE', "%{$foundHash}%")
                  ->orWhere('qr_payload', 'LIKE', "%{$foundHash}%");
            })
            ->orderByDesc('is_used')
            ->orderBy('id', 'asc')
            ->first();

            if ($ticket) return $ticket;
        }

        // 5. Búsqueda por número de recibo / venta en TicketSale con resolución DETERMINÍSTICA
        if ($receiptNo || str_starts_with($raw, 'REC-') || preg_match('/^REC\d+/i', $raw)) {
            $searchReceipt = $receiptNo ?: $raw;
            $numOnly = preg_replace('/[^0-9]/', '', $searchReceipt);

            $saleQuery = TicketSale::query();
            if ($effectiveEventId) {
                $saleQuery->where('event_id', $effectiveEventId);
            }

            $sale = (clone $saleQuery)->where(function ($q) use ($searchReceipt, $numOnly) {
                $q->where('receipt_number', $searchReceipt);
                if (!empty($numOnly)) {
                    $q->orWhere('receipt_number', 'REC-' . str_pad($numOnly, 6, '0', STR_PAD_LEFT))
                      ->orWhere('receipt_number', 'LIKE', "%{$numOnly}%");
                }
            })->first();

            if ($sale) {
                // Obtener boletos existentes de esta venta ordenados por ID ascendente
                $saleTickets = EventTicket::where('ticket_sale_id', $sale->id)
                    ->orderBy('id', 'asc')
                    ->get();

                // Si la venta no tenía ningún boleto generado en event_tickets (venta legacy previa)
                if ($saleTickets->isEmpty()) {
                    $qty = max(1, (int) $sale->quantity);
                    for ($idx = 1; $idx <= $qty; $idx++) {
                        $payload = "VIVEGO|EVT-{$sale->event_id}|REC-{$sale->receipt_number}|TICK-{$idx}";
                        $valHash = 'VG' . strtoupper(substr(md5($sale->receipt_number . $idx), 0, 8));

                        EventTicket::create([
                            'event_id' => $sale->event_id,
                            'ticket_sale_id' => $sale->id,
                            'ticket_code' => "TK-{$sale->receipt_number}-{$idx}",
                            'ticket_number' => $idx,
                            'zone_name' => $sale->zone_name,
                            'unit_price' => $sale->unit_price,
                            'qr_payload' => $payload,
                            'validation_hash' => $valHash,
                            'buyer_name' => $sale->buyer_name,
                            'buyer_dni' => $buyerDni ?: $sale->buyer_dni,
                            'source' => $sale->seller_name ?: 'pos_sale',
                            'is_used' => false,
                            'status' => 'valid',
                        ]);
                    }
                    $saleTickets = EventTicket::where('ticket_sale_id', $sale->id)->orderBy('id', 'asc')->get();
                }

                if ($saleTickets->isNotEmpty()) {
                    if ($hasTickIdx) {
                        // A) Primero verificar si coincide directamente con el ticket_number numérico
                        $matchedByNum = $saleTickets->where('ticket_number', $tickIdx)->sortByDesc('is_used')->first();
                        if ($matchedByNum) {
                            if ($foundHash && empty($matchedByNum->validation_hash)) {
                                $matchedByNum->validation_hash = $foundHash;
                                $matchedByNum->save();
                            }
                            return $matchedByNum;
                        }

                        // B) Si no, mapear determinísticamente por orden 1-based (TICK-1 -> primer boleto de la compra, TICK-2 -> segundo)
                        // NUNCA buscar por 'is_used = false' para evitar que un mismo QR consuma boletos adicionales
                        $zeroIndex = $tickIdx - 1;
                        if ($zeroIndex >= 0 && $zeroIndex < $saleTickets->count()) {
                            $ticket = $saleTickets->values()->get($zeroIndex);
                            if ($foundHash && empty($ticket->validation_hash)) {
                                $ticket->validation_hash = $foundHash;
                                $ticket->save();
                            }
                            return $ticket;
                        }
                    } else {
                        // Si se buscó manualmente solo por número de recibo o QR sin índice:
                        // Opción A: Resolución estrictamente determinística de uso único. Si ya fue escaneado,
                        // priorizar el boleto que ya fue usado para bloquear cualquier intento repetido inmediatamente.
                        return $saleTickets->sortByDesc('is_used')->first();
                    }
                }

                // Si el índice solicitado no existe en esta venta, NO crear boletos ficticios
                return null;
            }
        }

        // 6. Si el input directo es un hash tipo VGXXXXXXXX
        if (str_starts_with(strtoupper($raw), 'VG') && strlen($raw) >= 6) {
            $upperRaw = strtoupper($raw);
            $ticket = (clone $ticketQuery)->where(function ($q) use ($upperRaw) {
                $q->where('validation_hash', $upperRaw)
                  ->orWhere('validation_hash', 'LIKE', "%{$upperRaw}%")
                  ->orWhere('qr_payload', 'LIKE', "%{$upperRaw}%");
            })
            ->orderByDesc('is_used')
            ->orderBy('id', 'asc')
            ->first();

            if ($ticket) return $ticket;
        }

        // 7. Búsqueda por DNI del comprador si se extrajo
        if ($buyerDni && strlen($buyerDni) >= 6) {
            $saleQuery = TicketSale::where('buyer_dni', $buyerDni);
            if ($effectiveEventId) {
                $saleQuery->where('event_id', $effectiveEventId);
            }
            $sale = $saleQuery->first();
            if ($sale) {
                $saleTickets = EventTicket::where('ticket_sale_id', $sale->id)->orderBy('id', 'asc')->get();
                if ($saleTickets->isNotEmpty()) {
                    if ($saleTickets->count() === 1) {
                        return $saleTickets->first();
                    }
                    if ($hasTickIdx && ($tickIdx - 1) < $saleTickets->count()) {
                        return $saleTickets->values()->get($tickIdx - 1);
                    }
                    // Opción A: Resolución determinística de uso único, priorizando boletos usados para bloquear repeticiones
                    return $saleTickets->sortByDesc('is_used')->first();
                }
            }
        }

        // 8. Búsqueda flexible por subcadenas en qr_payload o ticket_code
        $ticket = (clone $ticketQuery)->where(function ($q) use ($raw) {
            $q->where('qr_payload', 'LIKE', "%{$raw}%")
              ->orWhere('ticket_code', 'LIKE', "%{$raw}%");
        })
        ->orderByDesc('is_used')
        ->orderBy('id', 'asc')
        ->first();

        return $ticket;
    }

    /**
     * Sincroniza ventas de Taquilla y Web existentes con la tabla event_tickets solo si la venta no tiene boletos.
     */
    private function syncLegacySalesTickets(Event $event): void
    {
        $sales = TicketSale::where('event_id', $event->id)->get();
        foreach ($sales as $sale) {
            // Si la venta YA tiene registros en event_tickets, NO duplicar bajo ninguna circunstancia
            if (EventTicket::where('ticket_sale_id', $sale->id)->exists()) {
                continue;
            }

            $tData = is_array($sale->tickets_data) ? $sale->tickets_data : (json_decode($sale->tickets_data ?? '[]', true) ?? []);
            $items = $tData['items'] ?? (is_array($tData) ? $tData : []);
            
            if (!is_array($items) || empty($items)) {
                // Si no hay items desglose, crear por la cantidad de la venta
                $qty = max(1, (int)$sale->quantity);
                for ($idx = 1; $idx <= $qty; $idx++) {
                    $payload = "VIVEGO|EVT-{$event->id}|REC-{$sale->receipt_number}|TICK-{$idx}";
                    $valHash = 'VG' . strtoupper(substr(md5($sale->receipt_number . $idx), 0, 8));

                    EventTicket::firstOrCreate(
                        [
                            'event_id' => $event->id,
                            'ticket_sale_id' => $sale->id,
                            'ticket_number' => $idx,
                        ],
                        [
                            'ticket_code' => "TK-{$sale->receipt_number}-{$idx}",
                            'zone_name' => $sale->zone_name,
                            'unit_price' => $sale->unit_price,
                            'qr_payload' => $payload,
                            'validation_hash' => $valHash,
                            'buyer_name' => $sale->buyer_name,
                            'buyer_dni' => $sale->buyer_dni,
                            'source' => $sale->seller_name ?: 'pos_sale',
                            'is_used' => false,
                            'status' => 'valid',
                        ]
                    );
                }
                continue;
            }

            $numIndex = 0;
            foreach ($items as $t) {
                if (!is_array($t)) continue;
                $numIndex++;
                $payload = $t['qr_payload'] ?? "VIVEGO|EVT-{$event->id}|REC-{$sale->receipt_number}|TICK-{$numIndex}";
                $valHash = $t['validation_hash'] ?? ('VG' . strtoupper(substr(md5($sale->receipt_number . $numIndex), 0, 8)));

                EventTicket::firstOrCreate(
                    [
                        'event_id' => $event->id,
                        'ticket_sale_id' => $sale->id,
                        'ticket_number' => $numIndex,
                    ],
                    [
                        'ticket_code' => $t['ticket_code'] ?? "TK-{$sale->receipt_number}-{$numIndex}",
                        'zone_name' => $t['zone'] ?? ($t['name'] ?? $sale->zone_name),
                        'unit_price' => $t['price'] ?? $sale->unit_price,
                        'qr_payload' => $payload,
                        'validation_hash' => $valHash,
                        'buyer_name' => $t['buyer_name'] ?? $sale->buyer_name,
                        'buyer_dni' => $t['buyer_dni'] ?? $sale->buyer_dni,
                        'source' => $sale->seller_name ?: 'pos_sale',
                        'is_used' => false,
                        'status' => 'valid',
                    ]
                );
            }
        }
    }

    /**
     * Vincula y bloquea exclusivamente un dispositivo/sesión para un código QR/token.
     */
    public function claimDeviceSession(Request $request, Event $event): JsonResponse
    {
        $validated = $request->validate([
            'device_token' => 'required|string',
            'session_uuid' => 'required|string',
            'device_name' => 'nullable|string',
        ]);

        $token = trim($validated['device_token']);
        $uuid = trim($validated['session_uuid']);
        $name = trim($validated['device_name'] ?? 'Móvil Scanner');

        $cacheKey = "vg_device_claim_{$event->id}_{$token}";
        $claim = Cache::get($cacheKey);

        if ($claim && is_array($claim)) {
            // Si la sesión guardada es de OTRO celular o navegador
            if ($claim['session_uuid'] !== $uuid) {
                $lastSeen = isset($claim['last_seen']) ? Carbon::parse($claim['last_seen']) : null;
                // Si estuvo activo recientemente (menos de 12 horas)
                if ($lastSeen && $lastSeen->diffInHours(now()) < 12) {
                    return response()->json([
                        'success' => false,
                        'status' => 'already_claimed',
                        'message' => "Este código QR de terminal ya está siendo utilizado por otro dispositivo ({$claim['device_name']}).",
                        'claimed_by' => $claim['device_name'],
                        'claimed_at' => $claim['claimed_at'] ?? null,
                    ], 409);
                }
            }
        }

        // Registrar o actualizar reclamo exclusivo
        $claimData = [
            'session_uuid' => $uuid,
            'device_name' => $name,
            'claimed_at' => ($claim && $claim['session_uuid'] === $uuid && isset($claim['claimed_at'])) ? $claim['claimed_at'] : now()->format('d/m/Y h:i A'),
            'last_seen' => now()->toDateTimeString(),
        ];
        Cache::put($cacheKey, $claimData, now()->addHours(24));

        return response()->json([
            'success' => true,
            'status' => 'claimed',
            'message' => 'Dispositivo vinculado exclusivamente con éxito.',
            'claim' => $claimData,
        ]);
    }

    /**
     * Libera la vinculación de un dispositivo/token para permitir escanearlo en otro celular.
     */
    public function releaseDeviceSession(Request $request, Event $event): JsonResponse
    {
        $token = trim($request->input('device_token') ?? '');
        if ($token) {
            $cacheKey = "vg_device_claim_{$event->id}_{$token}";
            Cache::forget($cacheKey);
        }

        return response()->json([
            'success' => true,
            'message' => 'Vinculación de dispositivo liberada correctamente.',
        ]);
    }

    /**
     * Consulta el estado de vinculación de una lista de tokens de dispositivos.
     */
    public function getDevicesStatus(Request $request, Event $event): JsonResponse
    {
        $tokens = $request->input('tokens', []);
        $statuses = [];

        if (is_array($tokens)) {
            foreach ($tokens as $tok) {
                $tok = trim((string) $tok);
                if (!$tok) continue;
                $cacheKey = "vg_device_claim_{$event->id}_{$tok}";
                $claim = Cache::get($cacheKey);
                $statuses[$tok] = $claim ? [
                    'claimed' => true,
                    'device_name' => $claim['device_name'] ?? 'Móvil',
                    'claimed_at' => $claim['claimed_at'] ?? '',
                ] : [
                    'claimed' => false,
                ];
            }
        }

        return response()->json([
            'success' => true,
            'statuses' => $statuses,
        ]);
    }

    /**
     * Registra un evento de escaneo (válido, duplicado, inválido, otro evento) en el historial del evento.
     */
    protected function recordScanLog(int $eventId, array $entry): void
    {
        $cacheKey = "vivego_scan_history_logs_evt_{$eventId}";
        $logs = Cache::get($cacheKey);

        if (!is_array($logs)) {
            $logs = [];
            // Precargar los últimos tickets escaneados en DB si aún no había historial en caché
            $pastTickets = EventTicket::where('event_id', $eventId)
                ->where('is_used', true)
                ->where('status', '!=', 'upgraded')
                ->where('status', '!=', 'cancelled')
                ->orderBy('checked_in_at', 'desc')
                ->take(50)
                ->get();

            foreach ($pastTickets as $chk) {
                $logs[] = [
                    'id' => 'LOG_DB_' . $chk->id,
                    'timestamp' => $chk->checked_in_at ? $chk->checked_in_at->format('Y-m-d H:i:s') : now()->format('Y-m-d H:i:s'),
                    'time_formatted' => $chk->checked_in_at ? $chk->checked_in_at->format('h:i:s A') : now()->format('h:i:s A'),
                    'date_formatted' => $chk->checked_in_at ? $chk->checked_in_at->format('d/m/Y') : now()->format('d/m/Y'),
                    'device_name' => $chk->scanned_by ?: 'Puerta Principal',
                    'status' => 'granted',
                    'status_label' => 'Acceso Permitido',
                    'badge_class' => 'badge-green',
                    'ticket_code' => $chk->ticket_code,
                    'validation_hash' => $chk->validation_hash ?: ('VG' . strtoupper(substr(md5($chk->id), 0, 8))),
                    'buyer_name' => $chk->buyer_name ?: 'Asistente',
                    'buyer_dni' => $chk->buyer_dni ?: '-',
                    'zone_name' => $chk->zone_name ?: 'General',
                    'unit_price' => 'S/ ' . number_format($chk->unit_price, 2),
                    'ticket_type' => $chk->ticket_type,
                    'message' => 'Ingreso validado correctamente',
                ];
            }
        }

        // Prepend new log
        array_unshift($logs, $entry);

        // Limitar a los 400 registros más recientes
        $logs = array_slice($logs, 0, 400);

        Cache::put($cacheKey, $logs, now()->addDays(7));
    }

    /**
     * Obtiene el historial consolidado de escaneos realizados por todos los dispositivos.
     */
    public function getDeviceScanLogs(Request $request, Event $event): JsonResponse
    {
        $cacheKey = "vivego_scan_history_logs_evt_{$event->id}";
        $logs = Cache::get($cacheKey);

        if (!is_array($logs)) {
            $logs = [];
            $pastTickets = EventTicket::where('event_id', $event->id)
                ->where('is_used', true)
                ->where('status', '!=', 'upgraded')
                ->where('status', '!=', 'cancelled')
                ->orderBy('checked_in_at', 'desc')
                ->take(50)
                ->get();

            foreach ($pastTickets as $chk) {
                $logs[] = [
                    'id' => 'LOG_DB_' . $chk->id,
                    'timestamp' => $chk->checked_in_at ? $chk->checked_in_at->format('Y-m-d H:i:s') : now()->format('Y-m-d H:i:s'),
                    'time_formatted' => $chk->checked_in_at ? $chk->checked_in_at->format('h:i:s A') : now()->format('h:i:s A'),
                    'date_formatted' => $chk->checked_in_at ? $chk->checked_in_at->format('d/m/Y') : now()->format('d/m/Y'),
                    'device_name' => $chk->scanned_by ?: 'Puerta Principal',
                    'status' => 'granted',
                    'status_label' => 'Acceso Permitido',
                    'badge_class' => 'badge-green',
                    'ticket_code' => $chk->ticket_code,
                    'validation_hash' => $chk->validation_hash ?: ('VG' . strtoupper(substr(md5($chk->id), 0, 8))),
                    'buyer_name' => $chk->buyer_name ?: 'Asistente',
                    'buyer_dni' => $chk->buyer_dni ?: '-',
                    'zone_name' => $chk->zone_name ?: 'General',
                    'unit_price' => 'S/ ' . number_format($chk->unit_price, 2),
                    'ticket_type' => $chk->ticket_type,
                    'message' => 'Ingreso validado correctamente',
                ];
            }
            Cache::put($cacheKey, $logs, now()->addDays(7));
        }

        // Estadísticas y listado de terminales
        $total = count($logs);
        $grantedCount = 0;
        $alreadyUsedCount = 0;
        $errorCount = 0;
        $devicesMap = [];

        foreach ($logs as $item) {
            $st = $item['status'] ?? 'unknown';
            if ($st === 'granted') {
                $grantedCount++;
            } elseif ($st === 'already_used') {
                $alreadyUsedCount++;
            } else {
                $errorCount++;
            }

            $dev = $item['device_name'] ?? 'Móvil';
            if (!isset($devicesMap[$dev])) {
                $devicesMap[$dev] = [
                    'name' => $dev,
                    'total' => 0,
                    'granted' => 0,
                    'already_used' => 0,
                    'errors' => 0,
                ];
            }
            $devicesMap[$dev]['total']++;
            if ($st === 'granted') $devicesMap[$dev]['granted']++;
            elseif ($st === 'already_used') $devicesMap[$dev]['already_used']++;
            else $devicesMap[$dev]['errors']++;
        }

        return response()->json([
            'success' => true,
            'logs' => $logs,
            'stats' => [
                'total' => $total,
                'granted_count' => $grantedCount,
                'already_used_count' => $alreadyUsedCount,
                'error_count' => $errorCount,
                'devices_count' => count($devicesMap),
            ],
            'devices' => array_values($devicesMap),
        ]);
    }

    /**
     * Limpia o reinicia el historial de escaneos de dispositivos para este evento.
     */
    public function clearDeviceScanLogs(Request $request, Event $event): JsonResponse
    {
        $cacheKey = "vivego_scan_history_logs_evt_{$event->id}";
        Cache::forget($cacheKey);

        return response()->json([
            'success' => true,
            'message' => 'Historial de escaneos de dispositivos vaciado exitosamente.',
        ]);
    }

    /**
     * Obtiene la lista de perfiles de scanner asignados a este evento desde la base de datos.
     */
    public function getScannerProfiles(Event $event): JsonResponse
    {
        $allDevices = Device::orderBy('id', 'desc')->get();
        $filtered = $allDevices->filter(function ($d) use ($event) {
            return $d->hasAccessToEvent($event->id);
        })->values();

        $accessUrl = route('web.scanner.direct', $event->id);

        $profiles = $filtered->map(function ($d) use ($accessUrl) {
            $d->ensurePin();
            return [
                'id' => $d->id,
                'name' => $d->name,
                'access_pin' => $d->access_pin,
                'status' => $d->status,
                'is_online' => $d->isOnline(),
                'scans_count' => (int) $d->scans_count,
                'last_scanned_at' => $d->last_scanned_at ? $d->last_scanned_at->format('d/m/Y h:i A') : 'Sin escaneos aún',
                'last_activity_at' => $d->last_activity_at ? $d->last_activity_at->diffForHumans() : 'Sin conexión',
                'access_url' => $accessUrl,
                'created_at' => $d->created_at ? $d->created_at->format('d/m/Y') : '',
            ];
        });

        return response()->json([
            'success' => true,
            'profiles' => $profiles,
            'access_url' => $accessUrl,
        ]);
    }

    /**
     * Crea un nuevo perfil de scanner con PIN automático del sistema para este evento.
     */
    public function createScannerProfile(Request $request, Event $event): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
        ]);

        $name = trim($validated['name']);
        $pin = Device::generateUniquePin();

        $device = Device::create([
            'name' => $name,
            'device_uuid' => (string) Str::uuid(),
            'pairing_token' => Str::random(32),
            'access_pin' => $pin,
            'status' => 'active',
            'assigned_events' => [$event->id],
            'scans_count' => 0,
        ]);

        $accessUrl = route('web.scanner.direct', $event->id);

        return response()->json([
            'success' => true,
            'message' => "¡Perfil '{$device->name}' creado con éxito con PIN {$device->access_pin}!",
            'profile' => [
                'id' => $device->id,
                'name' => $device->name,
                'access_pin' => $device->access_pin,
                'status' => $device->status,
                'is_online' => false,
                'scans_count' => 0,
                'last_scanned_at' => 'Sin escaneos aún',
                'last_activity_at' => 'Creado recién',
                'access_url' => $accessUrl,
            ],
        ]);
    }

    /**
     * Elimina un perfil de scanner de la base de datos.
     */
    public function deleteScannerProfile(Event $event, Device $device): JsonResponse
    {
        $name = $device->name;
        $device->delete();

        return response()->json([
            'success' => true,
            'message' => "Perfil de scanner '{$name}' eliminado correctamente.",
        ]);
    }

    /**
     * Alterna el estado activo / bloqueado de un perfil de scanner.
     */
    public function toggleScannerProfile(Event $event, Device $device): JsonResponse
    {
        $newStatus = $device->status === 'active' ? 'revoked' : 'active';
        $device->update(['status' => $newStatus]);

        $msg = $newStatus === 'active' ? "Perfil '{$device->name}' reactivado." : "Perfil '{$device->name}' desactivado.";

        return response()->json([
            'success' => true,
            'status' => $newStatus,
            'message' => $msg,
        ]);
    }

    /**
     * Inicia sesión del scanner móvil mediante el PIN único asignado.
     */
    public function loginScannerPin(Request $request, Event $event): JsonResponse
    {
        $validated = $request->validate([
            'pin' => 'required|string|min:4|max:10',
            'device_model' => 'nullable|string',
            'platform' => 'nullable|string',
        ]);

        $pin = trim($validated['pin']);
        $device = Device::where('access_pin', $pin)->first();

        if (!$device) {
            return response()->json([
                'success' => false,
                'message' => 'El PIN ingresado no existe o es incorrecto.',
            ], 404);
        }

        if ($device->status === 'revoked') {
            return response()->json([
                'success' => false,
                'message' => "El perfil '{$device->name}' se encuentra bloqueado o desactivado por el administrador.",
            ], 403);
        }

        if (!$device->hasAccessToEvent($event->id)) {
            return response()->json([
                'success' => false,
                'message' => "El perfil '{$device->name}' no está autorizado para este evento.",
            ], 403);
        }

        // Actualizar datos del dispositivo
        $device->update([
            'status' => 'active',
            'last_activity_at' => now(),
            'last_ip' => $request->ip(),
            'device_model' => $validated['device_model'] ?? ($device->device_model ?: 'Móvil Web'),
            'platform' => $validated['platform'] ?? ($device->platform ?: 'Web'),
        ]);

        // Guardar sesión en Laravel
        session([
            "scanner_device_{$event->id}" => [
                'id' => $device->id,
                'name' => $device->name,
                'access_pin' => $device->access_pin,
                'logged_at' => now()->toDateTimeString(),
            ]
        ]);

        return response()->json([
            'success' => true,
            'message' => "¡Acceso concedido! Bienvenido, {$device->name}.",
            'profile' => [
                'id' => $device->id,
                'name' => $device->name,
                'access_pin' => $device->access_pin,
                'scans_count' => (int) $device->scans_count,
            ],
        ]);
    }

    /**
     * Cierra la sesión activa del scanner móvil.
     */
    public function logoutScannerPin(Request $request, Event $event): JsonResponse
    {
        session()->forget("scanner_device_{$event->id}");

        return response()->json([
            'success' => true,
            'message' => 'Sesión cerrada exitosamente.',
        ]);
    }

    /**
     * Consulta el estado actual de la sesión del scanner móvil.
     */
    public function scannerSessionStatus(Request $request, Event $event): JsonResponse
    {
        $scannerSession = session("scanner_device_{$event->id}");
        $activeProfile = null;
        if ($scannerSession && !empty($scannerSession['id'])) {
            $activeProfile = Device::find($scannerSession['id']);
            if ($activeProfile && ($activeProfile->status !== 'active' || !$activeProfile->hasAccessToEvent($event->id))) {
                session()->forget("scanner_device_{$event->id}");
                $activeProfile = null;
            }
        }

        if ($activeProfile) {
            $activeProfile->update(['last_activity_at' => now()]);
            return response()->json([
                'authenticated' => true,
                'profile' => [
                    'id' => $activeProfile->id,
                    'name' => $activeProfile->name,
                    'access_pin' => $activeProfile->access_pin,
                    'scans_count' => (int) $activeProfile->scans_count,
                ],
            ]);
        }

        return response()->json([
            'authenticated' => false,
        ]);
    }
}

