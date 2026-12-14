<?php

namespace App\Services;

use App\Jobs\CreateCalendarEvent;
use App\Mail\AdvisorAlertMail;
use App\Models\BotMessageOption;
use App\Models\BotSession;
use App\Models\Cliente;
use App\Models\ConversationMessage;
use App\Models\CrmCliente;
use App\Models\CostoEvento;
use App\Models\Feriado;
use App\Models\Reserva;
use App\Services\RestaurantCapacity;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class BotEngine
{
    private ?BotSession $lastSession = null;

    /** Devuelve la sesión que procesó el último `process()`, evitando re-query en el job. */
    public function lastSession(): ?BotSession
    {
        return $this->lastSession;
    }

    /**
     * Procesa un mensaje entrante y devuelve las respuestas que el bot quiere mandar.
     * Loguea el inbound automáticamente. El logueo del outbound queda en manos del caller
     * (`BotSimulatorController` lo loguea localmente; `WhatsAppSender` lo loguea con
     * `wa_message_id` después de mandarlo a Meta).
     *
     * @return string[] Las respuestas a enviar al usuario, en orden.
     */
    public function process(string $from, string $text, ?int $channelId = null): array
    {
        $text = trim($text);

        $session = BotSession::firstOrCreate(
            ['numero_contacto' => $from],
            ['estado_actual' => 'INICIO', 'datos_parciales' => [], 'contador_invalidos' => 0, 'channel_id' => $channelId]
        );

        if ($session->etiqueta === 'finalizada') {
            $session->mergeEstado(['etiqueta' => 'abierta']);
        }

        // Si la conversación estaba archivada, el usuario volvió a escribir → desarchivar
        if ($session->is_archived) {
            $session->update(['is_archived' => false]);
        }

        $this->lastSession = $session;
        // Siempre registrar el inbound primero: aunque el bot esté en pausa global,
        // el mensaje tiene que aparecer en el inbox del asesor.
        $this->logInbound($session, $text);

        if ($this->isBotGloballyPaused()) {
            // Marcar como no leído para que el panel lo vea aunque la sesión no esté PAUSADA.
            if ($session->estado_actual !== 'PAUSADO') {
                $session->mergeEstado([
                    'unread_count' => ($session->unread_count ?? 0) + 1,
                ]);
            }
            return [];
        }

        return $this->dispatch($session, $text);
    }

    /** True si el bot está en pausa global (y el until todavía no venció). */
    public function isBotGloballyPaused(): bool
    {
        $config = \App\Models\RestaurantConfig::get();
        if (!$config->bot_pausado_global) {
            return false;
        }
        if ($config->bot_pausado_hasta) {
            $hasta = Carbon::parse($config->bot_pausado_hasta);
            if (Carbon::now()->gt($hasta)) {
                \App\Models\RestaurantConfig::clearCache();
                $config->forceFill(['bot_pausado_global' => false, 'bot_pausado_hasta' => null])->save();
                \App\Models\RestaurantConfig::clearCache();
                return false;
            }
        }
        return true;
    }

    /**
     * Persiste un mensaje saliente y lo asocia a la sesión.
     * Lo usan tanto el simulador (sin `$waMessageId`) como `WhatsAppSender` (con).
     */
    public function logOutbound(BotSession $session, string $body, ?string $waMessageId = null, string $sender = ConversationMessage::SENDER_BOT): ConversationMessage
    {
        $msg = ConversationMessage::create([
            'bot_session_id' => $session->id,
            'direction'      => ConversationMessage::DIRECTION_OUTBOUND,
            'sender'         => $sender,
            'body'           => $body,
            'wa_message_id'  => $waMessageId,
        ]);

        $session->mergeEstado(['last_message_at' => Carbon::now()]);

        return $msg;
    }

    private function dispatch(BotSession $session, string $text): array
    {
        // Estado PAUSADO
        if ($session->estado_actual === 'PAUSADO') {
            if ($session->timestamp_pausa && Carbon::now()->diffInHours($session->timestamp_pausa, false) <= -12) {
                $session->mergeEstado([
                    'estado_actual'    => 'INICIO',
                    'timestamp_pausa'  => null,
                ]);
                return $this->handleInicio($session);
            }
            $normalized = strtolower(trim($text));
            if (str_contains($normalized, 'reactivar') || $normalized === 'continuar') {
                $session->mergeEstado([
                    'estado_actual'   => 'INICIO',
                    'timestamp_pausa' => null,
                    'unread_count'    => 0,
                ]);
                return $this->handleInicio($session);
            }
            return [];
        }

        // Auto-reset tras 24h de inactividad en cualquier flujo activo
        if ($session->estado_actual !== 'INICIO'
            && $session->last_message_at
            && Carbon::now()->diffInHours($session->last_message_at, false) <= -24
        ) {
            $session->mergeEstado([
                'estado_actual'      => 'INICIO',
                'rama_activa'        => null,
                'subtipo_activo'     => null,
                'current_step'       => null,
                'datos_parciales'    => [],
                'contador_invalidos' => 0,
            ]);
            return $this->handleInicio($session);
        }

        // Trigger global de escalado (prioridad absoluta)
        // Excepción: en pasos donde 0 es una cantidad válida, solo escalar con palabras clave
        $lower = strtolower(trim($text));
        $stepsConCeroPorNumero = ['numero_adultos', 'menu_adultos'];
        $skipEscalate0 = in_array($session->current_step, $stepsConCeroPorNumero, true);
        if ((!$skipEscalate0 && $text === '0') || in_array($lower, ['atencion', 'asesor', 'quiero un asesor', 'necesito un asesor', 'hablar con asesor'], true)) {
            return $this->escalate($session, 'SOLICITUD_CLIENTE');
        }

        // Navegación hacia atrás
        if (in_array(strtolower($text), ['atras', 'atrás', 'volver', 'back'], true)) {
            return $this->handleBack($session);
        }

        // Salir / despedida global
        if (in_array(strtolower($text), ['salir', 'exit', 'chau', 'hasta luego', 'bye'], true)) {
            return $this->handleSalir($session);
        }

        // Respuestas a botones de plantilla de recordatorio
        if (strtoupper(trim($text)) === 'INFO') {
            return $this->handleTemplateInfo($session);
        }
        if (strtoupper(trim($text)) === 'CANCELAR') {
            return $this->handleTemplateCancelar($session);
        }

        return match ($session->estado_actual) {
            'INICIO'               => $this->handleInicio($session),
            'REGISTRO_CLIENTE'     => $this->handleRegistroCliente($session, $text),
            'CONFIRMANDO_NOMBRE'   => $this->handleConfirmandoNombre($session, $text),
            'MENU_PRINCIPAL'       => $this->handleMenuPrincipal($session, $text),
            'RECOLECTANDO_DATOS'   => $this->handleRecolectandoDatos($session, $text),
            'CONFIRMACION'         => $this->handleConfirmacion($session, $text),
            'COMPLETADO'           => $this->handleCompletado($session, $text),
            'CAMBIANDO_DATO'       => $this->handleCambiandoDato($session, $text),
            'CANCELANDO_RESERVA'   => $this->handleCancelandoReserva($session, $text),
            default                => $this->handleInicio($session),
        };
    }

    /** Público: lo usa ProcessIncomingWhatsAppMessage para dejar registrado un mensaje
     *  no-texto (audio/imagen/etc.) en el inbox aunque no pase por dispatch(). */
    public function logInbound(BotSession $session, string $body): void
    {
        ConversationMessage::create([
            'bot_session_id' => $session->id,
            'direction'      => ConversationMessage::DIRECTION_INBOUND,
            'sender'         => ConversationMessage::SENDER_USER,
            'body'           => $body,
        ]);

        $attrs = ['last_message_at' => Carbon::now()];
        if ($session->estado_actual === 'PAUSADO') {
            $attrs['unread_count'] = ($session->unread_count ?? 0) + 1;
        }
        $session->mergeEstado($attrs);
    }


    // ─── ESTADOS ──────────────────────────────────────────────────────────────

    private function handleInicio(BotSession $session): array
    {
        $cliente = Cliente::firstOrCreate(['numero_contacto' => $session->numero_contacto]);

        $session->mergeEstado(['id_cliente' => $cliente->id, 'contador_invalidos' => 0]);

        // If the channel has a default_flow, skip the main menu and jump straight to that flow.
        if ($session->channel?->default_flow === 'EVENTOS') {
            $session->mergeEstado([
                'estado_actual'      => 'RECOLECTANDO_DATOS',
                'rama_activa'        => 'EVENTOS',
                'subtipo_activo'     => null,
                'current_step'       => 'tipo_evento',
                'contador_invalidos' => 0,
                'datos_parciales'    => [],
            ]);
            return $this->renderOne('MSG_EVT_01');
        }

        if ($cliente->nombre_cliente) {
            $session->mergeEstado(['estado_actual' => 'MENU_PRINCIPAL']);
            return $this->renderOne('MSG_BIENVENIDA_CONOCIDO', ['nombre' => $cliente->nombre_cliente]);
        }

        $session->mergeEstado(['estado_actual' => 'REGISTRO_CLIENTE']);
        return $this->renderOne('MSG_REGISTRO_PEDIR_NOMBRE');
    }

    private function handleRegistroCliente(BotSession $session, string $text): array
    {
        if ($this->pareceSaludoNoNombre($text)) {
            // Es un saludo, no un nombre — volver a preguntar
            return $this->renderOne('MSG_REGISTRO_PEDIR_NOMBRE');
        }

        $nombre = trim($text);
        $datos  = array_merge($session->datos_parciales ?? [], ['_nombre_pendiente' => $nombre]);
        $session->mergeEstado([
            'datos_parciales'   => $datos,
            'estado_actual'     => 'CONFIRMANDO_NOMBRE',
            'contador_invalidos' => 0,
        ]);
        return $this->renderOne('MSG_REGISTRO_CONFIRMAR_NOMBRE', ['nombre' => $nombre]);
    }

    private function handleConfirmandoNombre(BotSession $session, string $text): array
    {
        $upper = strtoupper(trim($text));
        $esSi  = $upper === 'S' || $this->isAfirmacion($text);

        if (!$esSi) {
            // El usuario escribió su nombre correcto → preguntar de nuevo
            $nombre = trim($text);
            $datos  = array_merge($session->datos_parciales ?? [], ['_nombre_pendiente' => $nombre]);
            $session->mergeEstado(['datos_parciales' => $datos, 'contador_invalidos' => 0]);
            return $this->renderOne('MSG_REGISTRO_CONFIRMAR_NOMBRE', ['nombre' => $nombre]);
        }

        $nombre  = $session->datos_parciales['_nombre_pendiente'] ?? trim($text);
        $cliente = Cliente::find($session->id_cliente);
        $cliente?->update(['nombre_cliente' => $nombre]);

        $datos = $session->datos_parciales ?? [];
        unset($datos['_nombre_pendiente']);
        $session->mergeEstado([
            'datos_parciales'   => $datos,
            'estado_actual'     => 'MENU_PRINCIPAL',
            'contador_invalidos' => 0,
        ]);
        return $this->renderOne('MSG_REGISTRO_BIENVENIDA', ['nombre' => $nombre]);
    }

    private function handleMenuPrincipal(BotSession $session, string $text): array
    {
        $nombre = Cliente::find($session->id_cliente)?->nombre_cliente ?? 'cliente';
        $value  = BotMessages::resolveOptionValue('MENU_PRINCIPAL', $text, 'letter')
            ?? $this->resolveMenuAlias($text);

        if ($value === 'deportes') {
            Cliente::find($session->id_cliente)?->increment('contador_reservas_deportes');
            $session->mergeEstado([
                'estado_actual'  => 'COMPLETADO',
                'rama_activa'    => 'DEPORTES',
                'contador_invalidos' => 0,
            ]);
            return $this->renderOne('MSG_DEP_01');
        }

        if ($value === 'restaurante') {
            $session->mergeEstado([
                'estado_actual'      => 'RECOLECTANDO_DATOS',
                'rama_activa'        => 'RESTAURANTE',
                'subtipo_activo'     => null,
                'current_step'       => 'fecha',
                'contador_invalidos' => 0,
                'datos_parciales'    => ['_inicio_flujo_ts' => Carbon::now()->timestamp],
            ]);
            return $this->renderOne('MSG_RES_01');
        }

        if ($value === 'eventos') {
            $session->mergeEstado([
                'estado_actual'      => 'RECOLECTANDO_DATOS',
                'rama_activa'        => 'EVENTOS',
                'subtipo_activo'     => null,
                'current_step'       => 'tipo_evento',
                'contador_invalidos' => 0,
                'datos_parciales'    => [],
            ]);
            return $this->renderOne('MSG_EVT_01');
        }

        if ($value === 'asesor') {
            return $this->escalate($session, 'SOLICITUD_CLIENTE');
        }

        if ($value === 'cancelar_reserva') {
            return $this->iniciarCancelacion($session);
        }

        return $this->handleInvalid(
            $session,
            fn () => [BotMessages::render('MSG_BIENVENIDA_CONOCIDO', ['nombre' => $nombre])]
        );
    }

    // ─── CANCELACIÓN DE RESERVA (self-service, por número de contacto) ─────────

    /**
     * Busca las reservas activas del cliente de ESTA sesión (siempre filtrado por
     * id_cliente, nunca por un ID que mande el usuario) y arranca el flujo de
     * cancelación: confirma directo si hay una sola, o pide elegir si hay varias.
     */
    private function iniciarCancelacion(BotSession $session): array
    {
        $reservas = Reserva::where('id_cliente', $session->id_cliente)
            ->whereIn('estado_reserva', ['CONFIRMADA', 'PENDIENTE_CONFIRMACION'])
            ->orderBy('created_at')
            ->get()
            ->filter(fn (Reserva $r) => $this->esFechaHoyOFutura($r->datos['fecha'] ?? null))
            ->values();

        if ($reservas->isEmpty()) {
            $session->mergeEstado(['estado_actual' => 'COMPLETADO', 'rama_activa' => null, 'current_step' => null, 'contador_invalidos' => 0]);
            return ['No encontramos reservas activas a tu nombre para cancelar. Si necesitás algo más, escribinos cuando quieras 🌿'];
        }

        if ($reservas->count() === 1) {
            $reserva = $reservas->first();
            $this->saveDato($session, '_cancelar_reserva_id', $reserva->id);
            $session->mergeEstado(['estado_actual' => 'CANCELANDO_RESERVA', 'current_step' => 'confirmar', 'contador_invalidos' => 0]);

            return [
                "Esta es tu reserva:\n\n" . $this->resumenReservaCorta($reserva)
                . "\n\n¿Confirmás que querés *cancelarla*? Respondé *SI* o *NO*.",
            ];
        }

        $ids = $reservas->pluck('id')->values()->toArray();
        $this->saveDato($session, '_cancelar_ids', $ids);
        $session->mergeEstado(['estado_actual' => 'CANCELANDO_RESERVA', 'current_step' => 'elegir', 'contador_invalidos' => 0]);

        return [$this->buildElegirCancelacionMsg($ids)];
    }

    private function buildElegirCancelacionMsg(array $ids): string
    {
        $lines = ['Tenés varias reservas activas. ¿Cuál querés cancelar?', ''];
        foreach ($ids as $i => $id) {
            $reserva = Reserva::find($id);
            if (!$reserva) continue;
            $lines[] = ($i + 1) . '. ' . $this->resumenReservaCorta($reserva);
        }
        $lines[] = "\n*0.* Hablar con un asesor";

        return implode("\n", $lines);
    }

    /** Reservas con fecha ya pasada no interesan para cancelar (aunque el estado siga activo). */
    private function esFechaHoyOFutura(?string $fechaBot): bool
    {
        if (!$fechaBot) return false;

        try {
            return Carbon::createFromFormat('d/m/y', $fechaBot)->startOfDay()->gte(Carbon::today());
        } catch (\Exception) {
            return false;
        }
    }

    private function resumenReservaCorta(Reserva $reserva): string
    {
        $datos = $reserva->datos ?? [];
        $fecha = $datos['fecha'] ?? '';

        if ($reserva->rama_servicio === 'RESTAURANTE') {
            $hora = $datos['hora'] ?? '';
            return "🍽️ Restaurante — {$fecha}" . ($hora ? " {$hora}hs" : '');
        }

        $tipo = $datos['tipo_evento'] ?? 'Evento';
        $horaInicio = $datos['hora_inicio'] ?? '';

        return "🎉 {$tipo} — {$fecha}" . ($horaInicio ? " {$horaInicio}hs" : '');
    }

    private function handleCancelandoReserva(BotSession $session, string $text): array
    {
        $step = $session->current_step;

        if ($step === 'elegir') {
            $ids = $session->datos_parciales['_cancelar_ids'] ?? [];
            $num = rtrim(trim($text), " .):,;");
            $pos = ctype_digit($num) ? ((int) $num - 1) : -1;

            if ($pos < 0 || !isset($ids[$pos])) {
                return $this->handleInvalid($session, fn () => [$this->buildElegirCancelacionMsg($ids)]);
            }

            $reserva = Reserva::find($ids[$pos]);
            if (!$reserva) {
                return $this->handleInvalid($session, fn () => [$this->buildElegirCancelacionMsg($ids)]);
            }

            $this->saveDato($session, '_cancelar_reserva_id', $reserva->id);
            $session->mergeEstado(['current_step' => 'confirmar', 'contador_invalidos' => 0]);

            return [
                "Esta es la reserva elegida:\n\n" . $this->resumenReservaCorta($reserva)
                . "\n\n¿Confirmás que querés *cancelarla*? Respondé *SI* o *NO*.",
            ];
        }

        // step === 'confirmar'
        if ($this->isNegacion($text)) {
            $session->mergeEstado(['estado_actual' => 'COMPLETADO', 'rama_activa' => null, 'current_step' => null, 'contador_invalidos' => 0]);
            return ['Dale, no cancelé nada 🙌 Cualquier cosa, escribinos cuando quieras.'];
        }

        if (!$this->isAfirmacion($text)) {
            return $this->handleInvalid($session, fn () => ['¿Confirmás que querés *cancelarla*? Respondé *SI* o *NO*.']);
        }

        $reservaId = $session->datos_parciales['_cancelar_reserva_id'] ?? null;
        // Siempre re-validado contra id_cliente de la sesión: aunque el ID quedara
        // guardado en datos_parciales, nunca se cancela una reserva que no sea de
        // este número de contacto.
        $reserva = Reserva::where('id', $reservaId)->where('id_cliente', $session->id_cliente)->first();

        $session->mergeEstado(['estado_actual' => 'COMPLETADO', 'rama_activa' => null, 'current_step' => null, 'contador_invalidos' => 0]);

        if (!$reserva) {
            return ['No pudimos encontrar esa reserva. Si el problema persiste, escribinos y te ayudamos.'];
        }

        $reserva->update(['estado_reserva' => 'CANCELADA']);

        return ['✅ Listo, tu reserva fue cancelada. ¡Te esperamos la próxima! 🌿'];
    }

    private function handleRecolectandoDatos(BotSession $session, string $text): array
    {
        return match ($session->rama_activa) {
            'RESTAURANTE' => $this->stepRestaurante($session, $text),
            'EVENTOS'     => $this->stepEventos($session, $text),
            default       => $this->escalate($session, 'SOLICITUD_CLIENTE'),
        };
    }

    // ─── RESTAURANTE ──────────────────────────────────────────────────────────

    private function stepRestaurante(BotSession $session, string $text): array
    {
        $step = $session->current_step;

        switch ($step) {
            case 'fecha':
                $optsFecha = BotMessages::parseOptions('MSG_RES_01');
                unset($optsFecha['0']);
                if (isset($optsFecha[strtoupper(trim($text))])) {
                    $fecha = BotMessages::resolveFechaRestaurante($text);
                } else {
                    $parsed = $this->parseRestauranteDate($text);
                    if (!$parsed) {
                        return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_RES_01')]);
                    }
                    $fecha = $parsed->format('d/m/y');
                }
                $carbonFecha = Carbon::createFromFormat('d/m/y', $fecha);

                // §8c — Corte nocturno: después de las 20hs no se aceptan reservas para hoy.
                // Cubre tanto selección del menú (ya filtrada por buildFechaRestaurante)
                // como fechas ingresadas a mano ("hoy", "16/12", etc.).
                if ($carbonFecha->isSameDay(Carbon::today()) && Carbon::now()->hour >= 20) {
                    return $this->filterMsgs([
                        BotMessages::render('MSG_RES_FECHA_CORTE_NOCHE'),
                        BotMessages::render('MSG_RES_01'),
                    ]);
                }

                $esFutura = $carbonFecha->diffInDays(Carbon::today(), false) < -7;
                $this->saveDato($session, 'fecha', $fecha);
                $this->saveDato($session, 'fecha_es_futura', $esFutura);
                $esFdS = $carbonFecha->isWeekend() || Feriado::esFeriado($fecha);

                // Cutoff 11:00/11:30 solo sáb/dom/feriado (mismo criterio del mensaje MSG_RES_FINDE_ORDEN_LLEGADA).
                if ($blocked = $this->bloqueoOrdenLlegadaMismoDia($session, $carbonFecha, $esFdS)) {
                    return $blocked;
                }

                $this->saveDato($session, 'es_finde', $esFdS);
                $msgs = [];
                if ($esFdS) $msgs[] = BotMessages::render('MSG_RES_FIN_DE_SEMANA');
                $horaMsgId = $esFdS ? 'MSG_RES_FINDE_TURNOS' : 'MSG_RES_02';
                return array_merge($this->filterMsgs($msgs), $this->nextStep($session, 'hora', $horaMsgId));

            case 'hora':
                $esFinde = (bool) ($session->datos_parciales['es_finde'] ?? false);
                if ($esFinde) {
                    $hora = $this->resolveHoraFinde($text);
                    if (!$hora) {
                        // Si piden un horario que no es turno válido → por orden de llegada
                        $session->mergeEstado([
                            'estado_actual'   => 'INICIO',
                            'current_step'    => null,
                            'datos_parciales' => [],
                            'rama_activa'     => null,
                        ]);
                        return $this->renderOne('MSG_RES_FINDE_ORDEN_LLEGADA');
                    }
                } else {
                    $hora = $this->resolveHoraRestaurante($text);
                    if (!$hora) {
                        return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_RES_02')]);
                    }
                    $fechaGuardada = $session->datos_parciales['fecha'] ?? null;
                    if ($fechaGuardada) {
                        $carbonFechaR = Carbon::createFromFormat('d/m/y', $fechaGuardada);
                        if ($carbonFechaR->isSameDay(Carbon::today())) {
                            // $hora ya viene normalizada como "HH:MM" desde resolveHoraRestaurante().
                            [$hh, $mm] = array_map('intval', explode(':', $hora));
                            $horaMin   = $hh * 60 + $mm;
                            $ahoraMin  = Carbon::now()->hour * 60 + Carbon::now()->minute;
                            if ($horaMin <= $ahoraMin) {
                                return $this->filterMsgs([
                                    BotMessages::render('MSG_RES_HORA_PASADA'),
                                    BotMessages::render('MSG_RES_02'),
                                ]);
                            }
                        }
                    }
                }
                $this->saveDato($session, 'hora', $hora);
                return $this->nextStep($session, 'numero_personas', 'MSG_RES_03');

            case 'numero_personas':
                $personas = $this->resolvePersonasRestaurante($text);
                if (!$personas) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_RES_03')]);
                }
                // 15 o más personas (opción F o número ≥ 15) → aviso + asesor
                $upper15 = strtoupper(trim($text));
                $num15   = preg_match('/^(\d+)/', trim($text), $m15) ? (int)$m15[1] : 0;
                if ($upper15 === 'F' || $num15 >= 15) {
                    return array_merge(
                        $this->filterMsgs([BotMessages::render('MSG_RES_15PLUS')]),
                        $this->escalate($session, 'SOLICITUD_CLIENTE')
                    );
                }
                // Si el usuario tipeo un número directo, guardar ese número para el resumen
                $rawNum = preg_match('/^(\d+)/', trim($text), $mRaw) ? (int)$mRaw[1] : null;
                $displayPersonas = ($rawNum !== null) ? "{$rawNum} personas" : $personas;
                $this->saveDato($session, 'numero_personas', $displayPersonas);
                $nombre = Cliente::find($session->id_cliente)?->nombre_cliente ?? '';
                $this->saveDato($session, 'nombre_responsable', $nombre);
                // Mostrar selección de sector con capacidad disponible
                return $this->buildSectorStep($session);

            case 'sector':
                $datos     = $session->datos_parciales ?? [];
                $fecha       = $datos['fecha'] ?? '';
                $numPersonas = RestaurantCapacity::extractPersonas($datos['numero_personas'] ?? '');
                $upper       = strtoupper(trim($text));
                $sectorLabel = BotMessages::sectorRestaurante($upper);

                Log::info('[BOT][SECTOR] Entrada', [
                    'numero'          => $session->numero_contacto,
                    'input_raw'       => $text,
                    'input_upper'     => $upper,
                    'sector_label'    => $sectorLabel,
                    'fecha_reserva'   => $fecha,
                    'num_personas_raw'=> $datos['numero_personas'] ?? '',
                    'num_personas_int'=> $numPersonas,
                ]);

                if (!$sectorLabel) {
                    Log::warning('[BOT][SECTOR] Opción no reconocida', [
                        'numero' => $session->numero_contacto,
                        'input'  => $text,
                    ]);
                    return $this->handleInvalid($session, fn () => [$this->buildSectorMsg($session)]);
                }

                // Cupo por ventana ±1h del horario elegido (13:00/13:15/13:30 comparten cupo).
                // Sector específico → cupo del sector. "Sin preferencia" → cupo total del restaurante.
                $sectorKey = RestaurantCapacity::sectorKey($sectorLabel);
                $horaReserva = $datos['hora'] ?? null;
                if ($sectorKey !== null) {
                    $cerrado  = RestaurantCapacity::estaCerrado($sectorKey, $fecha);
                    $usadas   = RestaurantCapacity::personasEnSector($sectorKey, $fecha, $horaReserva);
                    $limite   = \App\Models\RestaurantConfig::get()->limiteParaSector($sectorKey);

                    Log::info('[BOT][SECTOR] Chequeo capacidad', [
                        'numero'      => $session->numero_contacto,
                        'sector_key'  => $sectorKey,
                        'fecha'       => $fecha,
                        'hora'        => $horaReserva,
                        'personas'    => $numPersonas,
                        'usadas'      => $usadas,
                        'limite'      => $limite,
                        'cerrado'     => $cerrado,
                        'tiene_lugar' => ($usadas + $numPersonas) <= $limite,
                    ]);

                    if ($cerrado) {
                        Log::warning('[BOT][SECTOR] Sector cerrado manualmente', [
                            'numero'     => $session->numero_contacto,
                            'sector_key' => $sectorKey,
                            'fecha'      => $fecha,
                        ]);
                        return [
                            "Ese sector no está disponible en este momento. ¿Tenés otra preferencia?",
                            $this->buildSectorMsg($session),
                        ];
                    }
                    if (!RestaurantCapacity::tieneCapacidad($sectorKey, $fecha, $numPersonas, $horaReserva)) {
                        Log::warning('[BOT][SECTOR] Sin capacidad', [
                            'numero'     => $session->numero_contacto,
                            'sector_key' => $sectorKey,
                            'fecha'      => $fecha,
                            'hora'       => $horaReserva,
                            'personas'   => $numPersonas,
                            'usadas'     => $usadas,
                            'limite'     => $limite,
                        ]);
                        // Disparar alerta de panel si el sector ya cruzó el umbral
                        // (cubre sobrecargas manuales que no pasaron por confirmación del bot).
                        RestaurantCapacity::checkAlertaOcupacion($sectorKey, $fecha, $horaReserva);
                        return [
                            "Ese sector no tiene lugar para {$numPersonas} personas en esa fecha y horario. ¿Tenés otra preferencia?",
                            $this->buildSectorMsg($session),
                        ];
                    }
                } elseif (!RestaurantCapacity::tieneCapacidadTotal($fecha, $numPersonas, $horaReserva)) {
                    $usadasTotal = RestaurantCapacity::personasEnRestaurante($fecha, $horaReserva);
                    $limiteTotal = RestaurantCapacity::limiteTotalRestaurante($fecha);
                    Log::warning('[BOT][SECTOR] Sin capacidad total (sin preferencia)', [
                        'numero'       => $session->numero_contacto,
                        'fecha'        => $fecha,
                        'hora'         => $horaReserva,
                        'personas'     => $numPersonas,
                        'usadas_total' => $usadasTotal,
                        'limite_total' => $limiteTotal,
                    ]);
                    return [
                        "En este momento no hay lugar para {$numPersonas} personas en esa fecha y horario. ¿Querés probar otro horario o hablar con un asesor? (escribí *0*)",
                        $this->buildSectorMsg($session),
                    ];
                }

                Log::info('[BOT][SECTOR] Sector confirmado', [
                    'numero'     => $session->numero_contacto,
                    'sector_key' => $sectorKey,
                    'sector'     => $sectorLabel,
                    'fecha'      => $fecha,
                    'personas'   => $numPersonas,
                ]);

                $this->saveDato($session, 'sector', $sectorLabel);
                $this->saveDato($session, 'sector_key', $sectorKey);
                return $this->skipMailIfKnown($session, 'MSG_RES_06', fn () => $this->goToConfirmacion($session));

            case 'mail_contacto':
                return $this->handleMailStep(
                    $session, $text,
                    fn () => $this->goToConfirmacion($session)
                );

            default:
                Log::warning('[BOT][STEP_RESTAURANTE] current_step desconocido, escalando', [
                    'numero'       => $session->numero_contacto,
                    'current_step' => $step,
                    'text'         => $text,
                ]);
                return $this->escalate($session, 'SOLICITUD_CLIENTE');
        }
    }

    // ─── EVENTOS ──────────────────────────────────────────────────────────────

    private function stepEventos(BotSession $session, string $text): array
    {
        $step    = $session->current_step;
        $subtipo = $session->subtipo_activo;

        // Paso universal: tipo_evento
        if ($step === 'tipo_evento') {
            $value = BotMessages::resolveOptionValue('EVT_TIPO', $text, 'number')
                ?? $this->resolveTipoEventoAlias($text);

            if ($value === null) {
                return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_01')]);
            }

            $label = BotMessageOption::where('options_key', 'EVT_TIPO')->where('value', $value)->value('label') ?? $value;
            $this->saveDato($session, 'tipo_evento', $label);
            $this->saveDato($session, 'tipo_evento_value', $value);

            // privado → asesor
            if ($value === 'privado') {
                return $this->escalate($session, 'SOLICITUD_CLIENTE');
            }
            $nuevoSubtipo = match($value) {
                'futbol' => 'FUTBOL',
                'padel'  => 'PADEL',
                'hockey' => 'HOCKEY',
                default  => 'GENERAL_EVT',
            };
            $this->pushHistory($session);
            $session->mergeEstado(['subtipo_activo' => $nuevoSubtipo, 'contador_invalidos' => 0]);

            if ($nuevoSubtipo === 'FUTBOL') {
                $session->mergeEstado(['current_step' => 'modalidad']);
                return $this->filterMsgs([
                    BotMessages::render('MSG_LINK_CUMPLE_NINOS'),
                    BotMessages::render('MSG_EVT_NINOS_PACK'),
                    BotMessages::render('MSG_EVT_MODALIDAD'),
                ]);
            }
            if ($nuevoSubtipo === 'PADEL') {
                $session->mergeEstado(['current_step' => 'fecha']);
                return $this->filterMsgs([
                    BotMessages::render('MSG_LINK_CUMPLE_PADEL'),
                    BotMessages::render('MSG_EVT_INFO_PADEL'),
                    BotMessages::render('MSG_EVT_02'),
                ]);
            }
            if ($nuevoSubtipo === 'HOCKEY') {
                $session->mergeEstado(['current_step' => 'fecha']);
                return $this->filterMsgs([
                    BotMessages::render('MSG_EVT_INFO_HOCKEY'),
                    BotMessages::render('MSG_EVT_02'),
                ]);
            }
            // GENERAL_EVT (adolescentes / adultos)
            $session->mergeEstado(['current_step' => 'fecha']);
            $responses = [];
            if ($value === 'adolescentes') {
                $responses[] = BotMessages::render('MSG_LINK_CUMPLE_ADOLESCENTES');
            }
            $responses[] = BotMessages::render('MSG_EVT_02');
            return $this->filterMsgs($responses);
        }

        return match($subtipo) {
            'NINOS', 'FUTBOL' => $this->stepFutbol($session, $text),
            'PADEL'           => $this->stepPadel($session, $text),
            'HOCKEY'          => $this->stepHockey($session, $text),
            default           => $this->stepGeneralEvt($session, $text),
        };
    }

    private function stepFutbol(BotSession $session, string $text): array
    {
        $step = $session->current_step;

        switch ($step) {
            case 'modalidad':
                $modalidad = BotMessages::resolveOption('MSG_EVT_MODALIDAD', $text);
                if (!$modalidad) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_MODALIDAD')]);
                }
                $this->saveDato($session, 'modalidad', BotMessages::findOptionKey('MSG_EVT_MODALIDAD', $text) ?? strtoupper(trim($text)));
                return $this->nextStep($session, 'fecha', 'MSG_EVT_02');

            case 'fecha':
                $dateFut = $this->parseEventDate($text);
                if (!$dateFut) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_02')]);
                }
                if (!$dateFut->isAfter(Carbon::today())) {
                    return $this->handleInvalid($session, fn () => [
                        BotMessages::render('MSG_EVT_FECHA_PASADA'),
                        BotMessages::render('MSG_EVT_02'),
                    ]);
                }
                $fechaStrFut  = $dateFut->format('d/m/y');
                $esFeriadoFut = Feriado::esFeriado($fechaStrFut);
                $this->saveDato($session, 'fecha', $fechaStrFut);
                $this->saveDato($session, 'es_feriado', $esFeriadoFut ? 1 : 2);
                $this->pushHistory($session);
                $session->mergeEstado(['current_step' => 'hora_inicio', 'contador_invalidos' => 0]);
                $msgs = [];
                if ($esFeriadoFut) $msgs[] = BotMessages::render('MSG_EVT_FERIADO_AVISO');
                $msgs[] = BotMessages::render('MSG_EVT_03_ENTERO', ['rango_horario' => $this->getRangoHorarioNinos($session)]);
                return $this->filterMsgs($msgs);

            case 'hora_inicio':
                $horaFut = $this->parseEventTime($text);
                if (!$horaFut) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_03_ENTERO', ['rango_horario' => $this->getRangoHorarioNinos($session)])]);
                }
                $horaIntFut = (int) explode(':', $horaFut)[0];
                if (!$this->validarHoraNinos($horaIntFut, $session)) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_03_ENTERO', ['rango_horario' => $this->getRangoHorarioNinos($session)])]);
                }
                $this->saveDato($session, 'hora_inicio', $horaIntFut);
                return $this->nextStep($session, 'nombre_hijo', 'MSG_EVT_NOMBRE_HIJO');

            case 'nombre_hijo':
                $raw = trim($text);
                if (empty($raw)) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_NOMBRE_HIJO')]);
                }
                $this->saveDato($session, 'nombre_hijo', $raw);
                return $this->nextStep($session, 'colegio', 'MSG_EVT_COLEGIO');

            case 'colegio':
                $raw = trim($text);
                if (empty($raw)) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_COLEGIO')]);
                }
                $this->saveDato($session, 'colegio', $raw);
                return $this->nextStep($session, 'numero_ninos', 'MSG_EVT_05');

            case 'numero_ninos':
                if (!ctype_digit($text) || (int)$text < 1) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_05')]);
                }
                if ((int)$text > 50) {
                    return $this->escalate($session, 'CAPACIDAD_EXCEDIDA');
                }
                $ninos = (int)$text;
                [$canchas, $coordinadores] = $this->calcularCanchasCoordinadores($ninos);
                $this->saveDatos($session, [
                    'numero_ninos'      => $ninos,
                    'num_canchas'       => $canchas,
                    'num_coordinadores' => $coordinadores,
                ]);
                $precio  = CostoEvento::precio('menu_ninos');
                $costo   = $ninos * $precio;
                $infoMsg = BotMessages::render('MSG_EVT_COSTO_MENU', [
                    'numero_ninos'         => $ninos,
                    'costo_menu_calculado' => number_format($costo, 0, ',', '.'),
                ]);
                $this->pushHistory($session);
                $session->mergeEstado(['current_step' => 'menu_preferido', 'contador_invalidos' => 0]);
                return $this->filterMsgs([$infoMsg, BotMessages::render('MSG_EVT_MENU')]);

            case 'menu_preferido':
                $menu = BotMessages::resolveOption('MSG_EVT_MENU', $text);
                if (!$menu) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_MENU')]);
                }
                $this->saveDato($session, 'menu_preferido', $menu);
                return $this->nextStep($session, 'numero_adultos', 'MSG_EVT_ADULTOS');

            case 'numero_adultos':
                if (!ctype_digit($text)) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_ADULTOS')]);
                }
                $adultos = (int)$text;
                $this->saveDato($session, 'numero_adultos', $adultos);
                if ($adultos > 0) {
                    $this->pushHistory($session);
                    $session->mergeEstado(['current_step' => 'menu_adultos', 'contador_invalidos' => 0]);
                    return $this->filterMsgs([BotMessages::render('MSG_EVT_MENU_ADULTOS', ['numero_adultos' => $adultos])]);
                }
                $this->saveDato($session, 'menu_adultos', 0);
                return $this->nextStep($session, 'alimentos_adicionales', 'MSG_EVT_ADICIONALES');

            case 'menu_adultos':
                $adultos = (int)$session->getDatos('numero_adultos', 0);
                if (!ctype_digit($text) || (int)$text < 0 || (int)$text > $adultos) {
                    return $this->handleInvalid($session, fn () => [
                        BotMessages::render('MSG_EVT_MENU_ADULTOS', ['numero_adultos' => $adultos])
                    ]);
                }
                $menuAdultosQty = (int)$text;
                $this->saveDato($session, 'menu_adultos', $menuAdultosQty);
                if ($menuAdultosQty > 0) {
                    return $this->nextStep($session, 'menu_adultos_tipo', 'MSG_EVT_MENU_ADULTOS_TIPO');
                }
                return $this->nextStep($session, 'alimentos_adicionales', 'MSG_EVT_ADICIONALES');

            case 'menu_adultos_tipo':
                $tipoLabel = BotMessages::resolveOption('MSG_EVT_MENU_ADULTOS_TIPO', $text);
                if (!$tipoLabel) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_MENU_ADULTOS_TIPO')]);
                }
                $this->saveDato($session, 'menu_adultos_tipo', strtoupper(trim($text)));
                return $this->nextStep($session, 'alimentos_adicionales', 'MSG_EVT_ADICIONALES');

            case 'alimentos_adicionales':
                if (strtolower($text) === 'ninguno') {
                    $this->saveDato($session, 'alimentos_adicionales', []);
                    return $this->nextStep($session, 'necesidades_especiales', 'MSG_EVT_NECESIDADES_ESPECIALES');
                }
                $optsAdic = BotMessages::parseOptions('MSG_EVT_ADICIONALES');
                unset($optsAdic['0'], $optsAdic['NINGUNO']);
                $partes  = array_map('trim', explode(',', $text));
                $validos = array_filter($partes, fn ($p) => isset($optsAdic[strtoupper($p)]));
                if (count($validos) !== count($partes) || empty($validos)) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_ADICIONALES')]);
                }
                $ids = array_values(array_unique(array_map('intval', $validos)));
                $this->saveDatos($session, [
                    'alimentos_adicionales'      => $ids,
                    'adicionales_pendientes_qty' => $ids,
                    'adicionales_qtys'           => [],
                ]);
                return $this->askNextAdicionalQty($session);

            default:
                if (str_starts_with($step, 'adicional_qty_')) {
                    return $this->handleAdicionalQty($session, $text);
                }
                return $this->stepFutbolLate($session, $text);
        }
    }

    private function stepPadel(BotSession $session, string $text): array
    {
        $step = $session->current_step;

        switch ($step) {
            case 'fecha':
                $datePad = $this->parseEventDate($text);
                if (!$datePad) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_02')]);
                }
                if (!$datePad->isAfter(Carbon::today())) {
                    return $this->handleInvalid($session, fn () => [
                        BotMessages::render('MSG_EVT_FECHA_PASADA'),
                        BotMessages::render('MSG_EVT_02'),
                    ]);
                }
                $fechaStrPad  = $datePad->format('d/m/y');
                $esFeriadoPad = Feriado::esFeriado($fechaStrPad);
                $this->saveDato($session, 'fecha', $fechaStrPad);
                $this->saveDato($session, 'es_feriado', $esFeriadoPad ? 1 : 2);
                $this->pushHistory($session);
                $session->mergeEstado(['current_step' => 'hora_inicio', 'contador_invalidos' => 0]);
                $msgs = [];
                if ($esFeriadoPad) $msgs[] = BotMessages::render('MSG_EVT_FERIADO_AVISO');
                $msgs[] = BotMessages::render('MSG_EVT_03_ENTERO', ['rango_horario' => $this->getRangoHorarioNinos($session)]);
                return $msgs;

            case 'hora_inicio':
                $horaPad = $this->parseEventTime($text);
                if (!$horaPad) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_03_ENTERO', ['rango_horario' => $this->getRangoHorarioNinos($session)])]);
                }
                $horaIntPad = (int) explode(':', $horaPad)[0];
                if (!$this->validarHoraNinos($horaIntPad, $session)) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_03_ENTERO', ['rango_horario' => $this->getRangoHorarioNinos($session)])]);
                }
                $this->saveDato($session, 'hora_inicio', $horaIntPad);
                return $this->nextStep($session, 'nombre_hijo', 'MSG_EVT_NOMBRE_HIJO');

            case 'nombre_hijo':
                $raw = trim($text);
                if (empty($raw)) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_NOMBRE_HIJO')]);
                }
                $this->saveDato($session, 'nombre_hijo', $raw);
                return $this->nextStep($session, 'colegio', 'MSG_EVT_COLEGIO');

            case 'colegio':
                $raw = trim($text);
                if (empty($raw)) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_COLEGIO')]);
                }
                $this->saveDato($session, 'colegio', $raw);
                return $this->nextStep($session, 'numero_ninos', 'MSG_EVT_05');

            case 'numero_ninos':
                if (!ctype_digit($text) || (int)$text < 1) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_05')]);
                }
                if ((int)$text > 40) {
                    return $this->escalate($session, 'CAPACIDAD_EXCEDIDA');
                }
                $ninosPad = (int)$text;
                $canchasPad = max(1, (int)ceil($ninosPad / 4));
                $this->saveDatos($session, [
                    'numero_ninos' => $ninosPad,
                    'num_canchas'  => $canchasPad,
                ]);
                $this->pushHistory($session);
                $session->mergeEstado(['current_step' => 'menu_preferido', 'contador_invalidos' => 0]);
                return $this->filterMsgs([BotMessages::render('MSG_EVT_MENU_PADEL')]);

            case 'menu_preferido':
                $menuPad = BotMessages::resolveOption('MSG_EVT_MENU_PADEL', $text);
                if (!$menuPad) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_MENU_PADEL')]);
                }
                $this->saveDato($session, 'menu_preferido', $menuPad);
                return $this->nextStep($session, 'numero_adultos', 'MSG_EVT_ADULTOS');

            case 'numero_adultos':
                if (!ctype_digit($text)) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_ADULTOS')]);
                }
                $adultosPad = (int)$text;
                $this->saveDato($session, 'numero_adultos', $adultosPad);
                if ($adultosPad > 0) {
                    $this->pushHistory($session);
                    $session->mergeEstado(['current_step' => 'menu_adultos', 'contador_invalidos' => 0]);
                    return $this->filterMsgs([BotMessages::render('MSG_EVT_MENU_ADULTOS', ['numero_adultos' => $adultosPad])]);
                }
                $this->saveDato($session, 'menu_adultos', 0);
                return $this->nextStep($session, 'alimentos_adicionales', 'MSG_EVT_ADICIONALES');

            case 'menu_adultos':
                $adultosPad2 = (int)$session->getDatos('numero_adultos', 0);
                if (!ctype_digit($text) || (int)$text < 0 || (int)$text > $adultosPad2) {
                    return $this->handleInvalid($session, fn () => [
                        BotMessages::render('MSG_EVT_MENU_ADULTOS', ['numero_adultos' => $adultosPad2])
                    ]);
                }
                $qtyPad = (int)$text;
                $this->saveDato($session, 'menu_adultos', $qtyPad);
                if ($qtyPad > 0) {
                    return $this->nextStep($session, 'menu_adultos_tipo', 'MSG_EVT_MENU_ADULTOS_TIPO');
                }
                return $this->nextStep($session, 'alimentos_adicionales', 'MSG_EVT_ADICIONALES');

            case 'menu_adultos_tipo':
                $tipoLabelPad = BotMessages::resolveOption('MSG_EVT_MENU_ADULTOS_TIPO', $text);
                if (!$tipoLabelPad) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_MENU_ADULTOS_TIPO')]);
                }
                $this->saveDato($session, 'menu_adultos_tipo', strtoupper(trim($text)));
                return $this->nextStep($session, 'alimentos_adicionales', 'MSG_EVT_ADICIONALES');

            case 'alimentos_adicionales':
                if (strtolower($text) === 'ninguno') {
                    $this->saveDato($session, 'alimentos_adicionales', []);
                    return $this->nextStep($session, 'necesidades_especiales', 'MSG_EVT_NECESIDADES_ESPECIALES');
                }
                $optsAdicPad = BotMessages::parseOptions('MSG_EVT_ADICIONALES');
                unset($optsAdicPad['0'], $optsAdicPad['NINGUNO']);
                $partesPad  = array_map('trim', explode(',', $text));
                $validosPad = array_filter($partesPad, fn ($p) => isset($optsAdicPad[strtoupper($p)]));
                if (count($validosPad) !== count($partesPad) || empty($validosPad)) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_ADICIONALES')]);
                }
                $idsPad = array_values(array_unique(array_map('intval', $validosPad)));
                $this->saveDatos($session, [
                    'alimentos_adicionales'      => $idsPad,
                    'adicionales_pendientes_qty' => $idsPad,
                    'adicionales_qtys'           => [],
                ]);
                return $this->askNextAdicionalQty($session);

            default:
                if (str_starts_with($step, 'adicional_qty_')) {
                    return $this->handleAdicionalQty($session, $text);
                }
                return $this->stepFutbolLate($session, $text);
        }
    }

    private function stepHockey(BotSession $session, string $text): array
    {
        $step = $session->current_step;

        switch ($step) {
            case 'fecha':
                $dateHok = $this->parseEventDate($text);
                if (!$dateHok) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_02')]);
                }
                if (!$dateHok->isAfter(Carbon::today())) {
                    return $this->handleInvalid($session, fn () => [
                        BotMessages::render('MSG_EVT_FECHA_PASADA'),
                        BotMessages::render('MSG_EVT_02'),
                    ]);
                }
                $fechaStrHok  = $dateHok->format('d/m/y');
                $esFeriadoHok = Feriado::esFeriado($fechaStrHok);
                $this->saveDato($session, 'fecha', $fechaStrHok);
                $this->saveDato($session, 'es_feriado', $esFeriadoHok ? 1 : 2);
                $this->pushHistory($session);
                $session->mergeEstado(['current_step' => 'hora_inicio', 'contador_invalidos' => 0]);
                $msgs = [];
                if ($esFeriadoHok) $msgs[] = BotMessages::render('MSG_EVT_FERIADO_AVISO');
                $msgs[] = BotMessages::render('MSG_EVT_03_HHMM');
                return $msgs;

            case 'hora_inicio':
                $horaHok = $this->parseEventTime($text);
                if (!$horaHok) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_03_HHMM')]);
                }
                $this->saveDato($session, 'hora_inicio', $horaHok);
                return $this->nextStep($session, 'nombre_hijo', 'MSG_EVT_NOMBRE_HIJO');

            case 'nombre_hijo':
                $rawHok = trim($text);
                if (empty($rawHok)) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_NOMBRE_HIJO')]);
                }
                $this->saveDato($session, 'nombre_hijo', $rawHok);
                return $this->nextStep($session, 'colegio', 'MSG_EVT_COLEGIO');

            case 'colegio':
                $rawHok2 = trim($text);
                if (empty($rawHok2)) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_COLEGIO')]);
                }
                $this->saveDato($session, 'colegio', $rawHok2);
                return $this->nextStep($session, 'numero_ninos', 'MSG_EVT_05');

            case 'numero_ninos':
                if (!ctype_digit($text) || (int)$text < 1) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_05')]);
                }
                $this->saveDato($session, 'numero_ninos', (int)$text);
                return $this->nextStep($session, 'necesidades_especiales', 'MSG_EVT_NECESIDADES_ESPECIALES');

            default:
                return $this->stepFutbolLate($session, $text);
        }
    }

    private function handleAdicionalQty(BotSession $session, string $text): array
    {
        if (!ctype_digit($text) || (int)$text < 1) {
            $step    = $session->current_step;
            $itemId  = (int)substr($step, strlen('adicional_qty_'));
            return $this->handleInvalid($session, fn () => [
                BotMessages::render('MSG_EVT_ADICIONAL_QTY', ['item_name' => BotMessages::adicionalLabel($itemId)])
            ]);
        }

        $step    = $session->current_step;
        $itemId  = (int)substr($step, strlen('adicional_qty_'));
        $qtys    = $session->getDatos('adicionales_qtys', []);
        $qtys[$itemId] = (int)$text;

        // Sacar este item de pendientes
        $pendientes = array_values(array_filter(
            $session->getDatos('adicionales_pendientes_qty', []),
            fn ($id) => $id !== $itemId
        ));
        $this->saveDatos($session, [
            'adicionales_qtys'           => $qtys,
            'adicionales_pendientes_qty' => $pendientes,
        ]);
        $session->mergeEstado(['contador_invalidos' => 0]);

        if (!empty($pendientes)) {
            return $this->askNextAdicionalQty($session);
        }

        return $this->nextStep($session, 'necesidades_especiales', 'MSG_EVT_NECESIDADES_ESPECIALES');
    }

    private function askNextAdicionalQty(BotSession $session): array
    {
        $pendientes = $session->getDatos('adicionales_pendientes_qty', []);
        $itemId     = $pendientes[0];
        $this->pushHistory($session);
        $session->mergeEstado(['current_step' => 'adicional_qty_' . $itemId, 'contador_invalidos' => 0]);
        return $this->filterMsgs([BotMessages::render('MSG_EVT_ADICIONAL_QTY', ['item_name' => BotMessages::adicionalLabel($itemId)])]);
    }

    private function stepFutbolLate(BotSession $session, string $text): array
    {
        $step = $session->current_step;

        switch ($step) {
            case 'necesidades_especiales':
                $necesidades = trim($text);
                if (empty($necesidades)) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_NECESIDADES_ESPECIALES')]);
                }
                $value = strtolower($necesidades) === 'ninguna' ? null : $necesidades;
                $this->saveDato($session, 'necesidades_especiales', $value);
                return $this->nextStep($session, 'extras_texto', 'MSG_EVT_EXTRAS');

            case 'extras_texto':
                $tieneExtras = strtolower($text) !== 'ninguno';
                $this->saveDatos($session, ['extras_texto' => $text, 'tiene_extras' => $tieneExtras]);
                return $this->skipMailIfKnown($session, 'MSG_EVT_MAIL', fn () => $this->nextStep($session, 'nombre_responsable', 'MSG_EVT_07'));

            case 'mail_contacto':
                return $this->handleMailStep(
                    $session, $text,
                    fn () => $this->nextStep($session, 'nombre_responsable', 'MSG_EVT_07'),
                    noAllowed: true
                );

            case 'nombre_responsable':
                $valorResp = BotMessages::resolveOptionValue('EVT_NOMBRE_RESPONSABLE', $text, 'number');
                if ($valorResp === null) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_07')]);
                }
                if ($valorResp === 'mi_nombre') {
                    $nombre = Cliente::find($session->id_cliente)?->nombre_cliente ?? '';
                    $this->saveDato($session, 'nombre_responsable', $nombre);
                    return $this->goToConfirmacion($session);
                }
                $this->pushHistory($session);
                $session->mergeEstado(['current_step' => 'nombre_responsable_custom', 'contador_invalidos' => 0]);
                return $this->filterMsgs([BotMessages::render('MSG_EVT_07_CUSTOM')]);

            case 'nombre_responsable_custom':
                $this->saveDato($session, 'nombre_responsable', $text);
                return $this->goToConfirmacion($session);

            default:
                Log::warning('[BOT][STEP_EVENTO] current_step desconocido, escalando', [
                    'numero'       => $session->numero_contacto,
                    'current_step' => $step,
                    'text'         => $text,
                ]);
                return $this->escalate($session, 'SOLICITUD_CLIENTE');
        }
    }

    private function stepGeneralEvt(BotSession $session, string $text): array
    {
        $step = $session->current_step;

        switch ($step) {
            case 'fecha':
                $dateGen = $this->parseEventDate($text);
                if (!$dateGen) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_02')]);
                }
                if (!$dateGen->isAfter(Carbon::today())) {
                    return $this->handleInvalid($session, fn () => [
                        BotMessages::render('MSG_EVT_FECHA_PASADA'),
                        BotMessages::render('MSG_EVT_02'),
                    ]);
                }
                $fechaStrGen  = $dateGen->format('d/m/y');
                $esFeriadoGen = Feriado::esFeriado($fechaStrGen);
                $this->saveDato($session, 'fecha', $fechaStrGen);
                $this->saveDato($session, 'es_feriado', $esFeriadoGen ? 1 : 2);
                $this->pushHistory($session);
                $session->mergeEstado(['current_step' => 'hora_inicio', 'contador_invalidos' => 0]);
                $msgsGen = [];
                if ($esFeriadoGen) $msgsGen[] = BotMessages::render('MSG_EVT_FERIADO_AVISO');
                $msgsGen[] = BotMessages::render('MSG_EVT_03_HHMM');
                return $msgsGen;

            case 'hora_inicio':
                $horaGen = $this->parseEventTime($text);
                if (!$horaGen) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_03_HHMM')]);
                }
                $this->saveDato($session, 'hora_inicio', $horaGen);
                return $this->nextStep($session, 'numero_personas', 'MSG_EVT_PERSONAS');

            case 'numero_personas':
                if (!ctype_digit($text) || (int)$text < 1 || (int)$text > 999) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_PERSONAS')]);
                }
                $this->saveDato($session, 'numero_personas', (int)$text);
                $msgs = [];
                if ((int)$text > 15) {
                    $msgs[] = BotMessages::render('MSG_EVT_PERSONAS_AVISO_MENU');
                }
                return array_merge($msgs, $this->nextStep($session, 'nombre_responsable', 'MSG_EVT_07'));

            case 'nombre_responsable':
                $valorRespG = BotMessages::resolveOptionValue('EVT_NOMBRE_RESPONSABLE', $text, 'number');
                if ($valorRespG === null) {
                    return $this->handleInvalid($session, fn () => [BotMessages::render('MSG_EVT_07')]);
                }
                if ($valorRespG === 'mi_nombre') {
                    $nombre = Cliente::find($session->id_cliente)?->nombre_cliente ?? '';
                    $this->saveDato($session, 'nombre_responsable', $nombre);
                    return $this->skipMailIfKnown($session, 'MSG_EVT_MAIL', fn () => $this->goToConfirmacion($session));
                }
                $this->pushHistory($session);
                $session->mergeEstado(['current_step' => 'nombre_responsable_custom', 'contador_invalidos' => 0]);
                return $this->filterMsgs([BotMessages::render('MSG_EVT_07_CUSTOM')]);

            case 'nombre_responsable_custom':
                $this->saveDato($session, 'nombre_responsable', $text);
                return $this->skipMailIfKnown($session, 'MSG_EVT_MAIL', fn () => $this->goToConfirmacion($session));

            case 'mail_contacto':
                return $this->handleMailStep(
                    $session, $text,
                    fn () => $this->goToConfirmacion($session),
                    noAllowed: true
                );

            default:
                Log::warning('[BOT][STEP_GENERAL_EVT] current_step desconocido, escalando', [
                    'numero'       => $session->numero_contacto,
                    'current_step' => $step,
                    'text'         => $text,
                ]);
                return $this->escalate($session, 'SOLICITUD_CLIENTE');
        }
    }

    // ─── CONFIRMACION ─────────────────────────────────────────────────────────

    private function handleConfirmacion(BotSession $session, string $text): array
    {
        // Determinar claves de confirmación dinámicamente desde el mensaje activo
        $msgId   = $session->rama_activa === 'RESTAURANTE'
            ? ($session->getDatos('fecha_es_futura', false) ? 'MSG_RES_CONFIRMACION_FUTURA' : 'MSG_RES_CONFIRMACION')
            : 'MSG_CONFIRMACION';
        $opts    = BotMessages::parseOptions($msgId, ['resumen' => '']);
        $keys    = array_values(array_filter(array_keys($opts), fn ($k) => $k !== '0'));
        $upper   = strtoupper(trim($text));

        // 1ra opción = confirmar (acepta SI, SÍ, CONFIRMAR, CONFIRMO, CONFIRMAMOS, y variantes con íes repetidas)
        $lower = strtolower(trim($text));
        $esConfirmar = $upper === ($keys[0] ?? 'SI')
            || $this->isAfirmacion($text);
        if ($esConfirmar) {
            return $this->confirmarReserva($session);
        }

        // 2da opción = cambiar
        $esCambiar = ($upper === ($keys[1] ?? 'CAMBIAR'))
            || in_array($lower, ['cambiar', 'cambio', 'modificar'], true);
        if ($esCambiar) {
            $this->saveDato($session, 'cambiando_paso', null);
            $session->mergeEstado(['estado_actual' => 'CAMBIANDO_DATO', 'contador_invalidos' => 0]);
            if ($session->rama_activa === 'RESTAURANTE') {
                return [$this->buildCambiarRestauranteMsg()];
            }
            return [$this->buildCambiarEventoMsg($session)];
        }

        return $this->handleInvalid($session, fn () => [$this->buildConfirmacionMsg($session)]);
    }

    private function confirmarReserva(BotSession $session): array
    {
        $datos    = $session->datos_parciales ?? [];
        $rama     = $session->rama_activa;

        // Si la fecha guardada ya pasó, rechazar y pedir que reinicie el flujo
        $fechaGuardada = $datos['fecha'] ?? null;
        if ($fechaGuardada) {
            try {
                $carbonGuardada = Carbon::createFromFormat('d/m/y', $fechaGuardada)->startOfDay();
                if ($carbonGuardada->lt(Carbon::today())) {
                    $session->mergeEstado([
                        'estado_actual'   => 'INICIO',
                        'current_step'    => null,
                        'datos_parciales' => [],
                        'rama_activa'     => null,
                        'subtipo_activo'  => null,
                    ]);
                    return [
                        "⚠️ La fecha de tu reserva ({$fechaGuardada}) ya pasó, por lo que no pudimos confirmarla.",
                        "Por favor iniciá una nueva reserva eligiendo una fecha válida.",
                        BotMessages::render('MSG_BIENVENIDA_CONOCIDO', ['nombre' => $session->cliente?->nombre_cliente ?? '']),
                    ];
                }

                // Re-chequear corte de orden de llegada al confirmar (no solo al elegir fecha).
                if ($rama === 'RESTAURANTE') {
                    $esFdS = $carbonGuardada->isWeekend() || Feriado::esFeriado($fechaGuardada);
                    if ($blocked = $this->bloqueoOrdenLlegadaMismoDia($session, $carbonGuardada, $esFdS)) {
                        return $blocked;
                    }
                }
            } catch (\Exception) {}
        }

        $esFutura = $datos['fecha_es_futura'] ?? false;

        $estado = match(true) {
            $rama === 'EVENTOS'                  => 'PENDIENTE_CONFIRMACION',
            $rama === 'RESTAURANTE' && $esFutura => 'PENDIENTE_CONFIRMACION',
            default                              => 'CONFIRMADA',
        };

        $presupuesto = $this->calcularPresupuesto($session);

        $reserva = Reserva::create([
            'id_cliente'        => $session->id_cliente,
            'rama_servicio'     => $rama,
            'subtipo'           => $session->subtipo_activo,
            'estado_reserva'    => $estado,
            'datos'             => $datos,
            'tiene_extras'      => $datos['tiene_extras'] ?? false,
            'presupuesto_total' => $presupuesto['total'] ?? null,
        ]);

        // Alerta de ocupación por sector: si es reserva de restaurante con sector elegido,
        // verificar si se superó el umbral y emitir notificación de panel si corresponde.
        if ($rama === 'RESTAURANTE' && isset($datos['sector_key']) && $datos['sector_key'] !== null) {
            RestaurantCapacity::checkAlertaOcupacion(
                $datos['sector_key'],
                $datos['fecha'] ?? '',
                $datos['hora'] ?? null,
            );
        }

        // Incrementar contador y actualizar CRM
        $counter = match($rama) {
            'RESTAURANTE' => 'contador_reservas_restaurante',
            'EVENTOS'     => 'contador_reservas_eventos',
            default       => null,
        };
        $cliente = Cliente::find($session->id_cliente);
        if ($counter) $cliente?->increment($counter);

        if ($cliente) {
            $crm = $cliente->crmOrCreate();
            $crmUpdate = ['fecha_ultimo_evento' => now()->toDateString()];
            if (($presupuesto['total'] ?? 0) > 0) {
                $crmUpdate['valor_lifetime'] = $crm->valor_lifetime + $presupuesto['total'];
            }
            $crm->update($crmUpdate);
        }

        if ($rama === 'RESTAURANTE' && $estado === 'CONFIRMADA') {
            $session->mergeEstado(['etiqueta' => 'confirmada']);
        }

        $unreadDelta = ($rama === 'EVENTOS') ? 1 : 0;
        $session->mergeEstado([
            'estado_actual'   => 'COMPLETADO',
            'contador_invalidos' => 0,
            'unread_count'    => ($session->unread_count ?? 0) + $unreadDelta,
        ]);

        if (config('services.google.calendar_id')) {
            CreateCalendarEvent::dispatch($reserva);
        }

        return [$estado === 'PENDIENTE_CONFIRMACION'
            ? BotMessages::render('MSG_RESERVA_PRECONFIRMADA')
            : BotMessages::render('MSG_RESERVA_EXITOSA')];
    }

    // ─── COMPLETADO ───────────────────────────────────────────────────────────

    private function handleCompletado(BotSession $session, string $text): array
    {
        // Ver precios de canchas
        if ($session->rama_activa === 'DEPORTES') {
            $lower = strtolower(trim($text));
            if (in_array($lower, ['ver', 'precio', 'precios', 'ver precios', 'ver precio'], true)) {
                return $this->renderOne('MSG_DEPORTES_PRECIOS_CANCHAS');
            }
        }

        // Si está en el flujo de deportes y escribe intención de cancelar/modificar → asesor
        if ($session->rama_activa === 'DEPORTES' && $this->isCancelOrModifyText($text)) {
            return $this->escalate($session, 'SOLICITUD_CLIENTE');
        }

        // Cualquier mensaje reinicia desde MENU_PRINCIPAL
        $session->mergeEstado([
            'estado_actual'   => 'MENU_PRINCIPAL',
            'rama_activa'     => null,
            'subtipo_activo'  => null,
            'current_step'    => null,
            'datos_parciales' => [],
            'contador_invalidos' => 0,
        ]);
        $nombre = Cliente::find($session->id_cliente)?->nombre_cliente ?? 'cliente';
        return $this->renderOne('MSG_BIENVENIDA_CONOCIDO', ['nombre' => $nombre]);
    }

    // ─── CAMBIAR DATO ─────────────────────────────────────────────────────────

    /** @return \Illuminate\Support\Collection<int,BotMessageOption> */
    private function resCambiarSteps()
    {
        return BotMessageOption::activos('RES_CAMBIAR_MENU');
    }

    private function buildCambiarRestauranteMsg(): string
    {
        return BotMessages::render('MSG_RES_CAMBIAR');
    }

    private function evtCambiarSubtipoEsNinos(BotSession $session): bool
    {
        return in_array($session->subtipo_activo, ['NINOS', 'FUTBOL', 'PADEL', 'HOCKEY'], true);
    }

    /** @return \Illuminate\Support\Collection<int,BotMessageOption> */
    private function evtCambiarSteps(BotSession $session)
    {
        return BotMessageOption::activos($this->evtCambiarSubtipoEsNinos($session) ? 'EVT_NINOS_CAMBIAR_MENU' : 'EVT_CAMBIAR_MENU');
    }

    private function buildCambiarEventoMsg(BotSession $session): string
    {
        return BotMessages::render($this->evtCambiarSubtipoEsNinos($session) ? 'MSG_EVT_NINOS_CAMBIAR' : 'MSG_EVT_CAMBIAR');
    }

    /** Elimina strings vacíos (mensajes archivados) de un array de mensajes a enviar. */
    private function filterMsgs(array $msgs): array
    {
        return array_values(array_filter($msgs, fn($m) => $m !== ''));
    }

    /** Render de un único mensaje pasando por filterMsgs para descartar archivados. */
    private function renderOne(string $msgId, array $vars = []): array
    {
        $rendered = BotMessages::render($msgId, $vars);
        if ($rendered === '') {
            Log::info('[BOT][RENDER] Mensaje archivado/vacío, omitiendo', ['msgId' => $msgId]);
        }
        return $this->filterMsgs([$rendered]);
    }

    private function handleCambiandoDato(BotSession $session, string $text): array
    {
        return $session->rama_activa === 'RESTAURANTE'
            ? $this->handleCambiandoDatoRestaurante($session, $text)
            : $this->handleCambiandoDatoEvento($session, $text);
    }

    private function handleCambiandoDatoRestaurante(BotSession $session, string $text): array
    {
        $datos         = $session->datos_parciales ?? [];
        $cambiandoPaso = $datos['cambiando_paso'] ?? null;

        if ($cambiandoPaso === 'confirmar_nombre_cliente') {
            $pendingNombre = $datos['_pending_nombre_cliente'] ?? null;
            $this->saveDato($session, 'cambiando_paso', null);
            $this->saveDato($session, '_pending_nombre_cliente', null);
            if ($pendingNombre && $this->isAfirmacion($text)) {
                $cliente = Cliente::find($session->id_cliente);
                if ($cliente) {
                    $cliente->nombre_cliente = $pendingNombre;
                    $cliente->save();
                }
            }
            $session->mergeEstado(['estado_actual' => 'CONFIRMACION', 'contador_invalidos' => 0]);
            return [$this->buildConfirmacionMsg($session)];
        }

        if ($cambiandoPaso === null) {
            $steps     = $this->resCambiarSteps();
            $count     = count($steps);
            $upperText = strtoupper(trim($text));
            $valid     = array_map('strval', range(1, $count));
            if (!in_array($upperText, $valid, true)) {
                return $this->handleInvalid($session, fn () => [$this->buildCambiarRestauranteMsg()]);
            }
            $pos  = (int)$upperText - 1;
            $paso = $steps[$pos]->value ?? null;
            if ($paso === null) {
                return $this->handleInvalid($session, fn () => [$this->buildCambiarRestauranteMsg()]);
            }
            $this->saveDato($session, 'cambiando_paso', $paso);
            $session->mergeEstado(['contador_invalidos' => 0]);
            if ($paso === 'mail_contacto') {
                $email = Cliente::find($session->id_cliente)?->mail_contacto;
                if ($email) {
                    $confirmMsg = BotMessages::render('MSG_CONFIRMAR_MAIL', ['mail' => $email]);
                    if ($confirmMsg !== '') {
                        $this->saveDato($session, '_mail_conocido', $email);
                        return [$confirmMsg];
                    }
                }
                return $this->renderOne('MSG_RES_06');
            }
            if ($paso === 'sector') {
                return [$this->buildSectorMsg($session)];
            }
            $esFinde = (bool) ($session->datos_parciales['es_finde'] ?? false);
            $msgMap = [
                'fecha'              => 'MSG_RES_01',
                'hora'               => $esFinde ? 'MSG_RES_FINDE_TURNOS' : 'MSG_RES_02',
                'numero_personas'    => 'MSG_RES_03',
                'nombre_responsable' => 'MSG_RES_05_CUSTOM',
            ];
            return $this->renderOne($msgMap[$paso]);
        }

        if ($cambiandoPaso === 'mail_contacto') {
            return $this->handleMailStep($session, $text, function () use ($session) {
                $this->saveDato($session, 'cambiando_paso', null);
                $session->mergeEstado(['estado_actual' => 'CONFIRMACION', 'contador_invalidos' => 0]);
                return [$this->buildConfirmacionMsg($session)];
            });
        }

        // Si está cambiando número de personas a 15+, escalamos igual que en el flujo normal
        if ($cambiandoPaso === 'numero_personas') {
            $upperC = strtoupper(trim($text));
            $numC   = preg_match('/^(\d+)/', trim($text), $mC) ? (int)$mC[1] : 0;
            if ($upperC === 'F' || $numC >= 15) {
                return array_merge(
                    $this->filterMsgs([BotMessages::render('MSG_RES_15PLUS')]),
                    $this->escalate($session, 'SOLICITUD_CLIENTE')
                );
            }
        }

        $result = $this->validateAndSaveCambio($session, $cambiandoPaso, $text);
        if ($result === false) {
            $msgMap = [
                'fecha'              => 'MSG_RES_01',
                'hora'               => 'MSG_RES_02',
                'numero_personas'    => 'MSG_RES_03',
                'nombre_responsable' => 'MSG_RES_05_CUSTOM',
                'mail_contacto'      => 'MSG_RES_06',
            ];
            return $this->handleInvalid($session, fn () => [BotMessages::render($msgMap[$cambiandoPaso] ?? 'MSG_RES_01')]);
        }

        // Si cambió el nombre, preguntar si también quiere actualizar su perfil
        if ($cambiandoPaso === 'nombre_responsable') {
            $nuevoNombre  = trim($text);
            $nombreActual = Cliente::find($session->id_cliente)?->nombre_cliente ?? '';
            if ($nuevoNombre !== $nombreActual) {
                $confirmMsg = BotMessages::render('MSG_ACTUALIZAR_NOMBRE_CLIENTE', ['nombre' => $nuevoNombre]);
                if ($confirmMsg !== '') {
                    $this->saveDato($session, '_pending_nombre_cliente', $nuevoNombre);
                    $this->saveDato($session, 'cambiando_paso', 'confirmar_nombre_cliente');
                    return [$confirmMsg];
                }
            }
        }

        $this->saveDato($session, 'cambiando_paso', null);
        $session->mergeEstado(['estado_actual' => 'CONFIRMACION', 'contador_invalidos' => 0]);
        return [$this->buildConfirmacionMsg($session)];
    }

    private function handleCambiandoDatoEvento(BotSession $session, string $text): array
    {
        $datos          = $session->datos_parciales ?? [];
        $cambiandoPaso  = $datos['cambiando_paso'] ?? null;
        $subtipo        = $session->subtipo_activo;
        $esSubtipoNinos = in_array($subtipo, ['NINOS', 'FUTBOL', 'PADEL', 'HOCKEY'], true);

        if ($cambiandoPaso === 'confirmar_nombre_cliente') {
            $pendingNombre = $datos['_pending_nombre_cliente'] ?? null;
            $this->saveDato($session, 'cambiando_paso', null);
            $this->saveDato($session, '_pending_nombre_cliente', null);
            if ($pendingNombre && $this->isAfirmacion($text)) {
                $cliente = Cliente::find($session->id_cliente);
                if ($cliente) {
                    $cliente->nombre_cliente = $pendingNombre;
                    $cliente->save();
                }
            }
            $session->mergeEstado(['estado_actual' => 'CONFIRMACION', 'contador_invalidos' => 0]);
            return [$this->buildConfirmacionMsg($session)];
        }

        if ($cambiandoPaso === null) {
            $steps     = $this->evtCambiarSteps($session);
            $count     = count($steps);
            $upper     = strtoupper(trim($text));
            $valid     = array_map('strval', range(1, $count));
            if (!in_array($upper, $valid, true)) {
                return $this->handleInvalid($session, fn () => [$this->buildCambiarEventoMsg($session)]);
            }
            $pos  = (int)$upper - 1;
            $paso = $steps[$pos]->value ?? null;
            if ($paso === null) {
                return $this->handleInvalid($session, fn () => [$this->buildCambiarEventoMsg($session)]);
            }
            $this->saveDato($session, 'cambiando_paso', $paso);
            $session->mergeEstado(['contador_invalidos' => 0]);
            if ($paso === 'mail_contacto') {
                $email = Cliente::find($session->id_cliente)?->mail_contacto;
                if ($email) {
                    $confirmMsg = BotMessages::render('MSG_CONFIRMAR_MAIL', ['mail' => $email]);
                    if ($confirmMsg !== '') {
                        $this->saveDato($session, '_mail_conocido', $email);
                        return [$confirmMsg];
                    }
                }
                return $this->renderOne('MSG_EVT_MAIL');
            }
            if ($paso === 'nombre_hijo') {
                return $this->renderOne('MSG_EVT_NOMBRE_HIJO');
            }
            if ($paso === 'hora_inicio' && $esSubtipoNinos && $subtipo !== 'HOCKEY') {
                return $this->renderOne('MSG_EVT_03_ENTERO', ['rango_horario' => $this->getRangoHorarioNinos($session)]);
            }
            $msgMap = [
                'fecha'              => 'MSG_EVT_02',
                'hora_inicio'        => 'MSG_EVT_03_HHMM',
                'numero_personas'    => 'MSG_EVT_PERSONAS',
                'nombre_responsable' => 'MSG_EVT_07',
            ];
            return $this->renderOne($msgMap[$paso]);
        }

        if ($cambiandoPaso === 'mail_contacto') {
            return $this->handleMailStep($session, $text, function () use ($session) {
                $this->saveDato($session, 'cambiando_paso', null);
                $session->mergeEstado(['estado_actual' => 'CONFIRMACION', 'contador_invalidos' => 0]);
                return [$this->buildConfirmacionMsg($session)];
            }, noAllowed: true);
        }

        $result = $this->validateAndSaveCambioEvento($session, $cambiandoPaso, $text);
        if ($result === 'fecha_pasada') {
            return $this->handleInvalid($session, fn () => [
                BotMessages::render('MSG_EVT_FECHA_PASADA'),
                BotMessages::render('MSG_EVT_02'),
            ]);
        }
        if ($result === false) {
            $esSubtipoNinosC = in_array($subtipo, ['NINOS', 'FUTBOL', 'PADEL', 'HOCKEY'], true);
            if ($cambiandoPaso === 'hora_inicio' && $esSubtipoNinosC && $subtipo !== 'HOCKEY') {
                return $this->handleInvalid($session, fn () => [
                    BotMessages::render('MSG_EVT_03_ENTERO', ['rango_horario' => $this->getRangoHorarioNinos($session)])
                ]);
            }
            $msgMap = [
                'fecha'                     => 'MSG_EVT_02',
                'hora_inicio'               => 'MSG_EVT_03_HHMM',
                'nombre_hijo'               => 'MSG_EVT_NOMBRE_HIJO',
                'numero_personas'           => 'MSG_EVT_PERSONAS',
                'nombre_responsable'        => 'MSG_EVT_07',
                'nombre_responsable_custom' => 'MSG_EVT_07_CUSTOM',
                'mail_contacto'             => 'MSG_EVT_MAIL',
            ];
            return $this->handleInvalid($session, fn () => [BotMessages::render($msgMap[$cambiandoPaso] ?? 'MSG_EVT_02')]);
        }
        if ($result === 'ask_custom_nombre') {
            $this->saveDato($session, 'cambiando_paso', 'nombre_responsable_custom');
            $session->mergeEstado(['contador_invalidos' => 0]);
            return $this->filterMsgs([BotMessages::render('MSG_EVT_07_CUSTOM')]);
        }

        // Si ingresó un nombre personalizado, preguntar si también quiere actualizar su perfil
        if ($cambiandoPaso === 'nombre_responsable_custom') {
            $nuevoNombre  = trim($text);
            $nombreActual = Cliente::find($session->id_cliente)?->nombre_cliente ?? '';
            if ($nuevoNombre !== $nombreActual) {
                $confirmMsg = BotMessages::render('MSG_ACTUALIZAR_NOMBRE_CLIENTE', ['nombre' => $nuevoNombre]);
                if ($confirmMsg !== '') {
                    $this->saveDato($session, '_pending_nombre_cliente', $nuevoNombre);
                    $this->saveDato($session, 'cambiando_paso', 'confirmar_nombre_cliente');
                    return [$confirmMsg];
                }
            }
        }

        $this->saveDato($session, 'cambiando_paso', null);
        $session->mergeEstado(['estado_actual' => 'CONFIRMACION', 'contador_invalidos' => 0]);

        $confirmMsg = $this->buildConfirmacionMsg($session);

        // Si cambió la fecha y ahora es feriado, avisar antes de mostrar la confirmación
        if ($cambiandoPaso === 'fecha' && ($session->datos_parciales['es_feriado'] ?? 2) === 1) {
            return $this->filterMsgs([BotMessages::render('MSG_EVT_FERIADO_AVISO'), $confirmMsg]);
        }

        return [$confirmMsg];
    }

    private function validateAndSaveCambioEvento(BotSession $session, string $campo, string $text): mixed
    {
        $subtipo        = $session->subtipo_activo;
        $esSubtipoNinos = in_array($subtipo, ['NINOS', 'FUTBOL', 'PADEL', 'HOCKEY'], true);

        switch ($campo) {
            case 'fecha':
                $date = $this->parseEventDate($text);
                if (!$date) return false;
                if (!$date->isAfter(Carbon::today())) return 'fecha_pasada';
                $fechaStr  = $date->format('d/m/y');
                $esFeriado = Feriado::esFeriado($fechaStr);
                $this->saveDato($session, 'fecha', $fechaStr);
                $this->saveDato($session, 'es_feriado', $esFeriado ? 1 : 2);
                return true;

            case 'nombre_hijo':
                $raw = trim($text);
                if (empty($raw)) return false;
                $this->saveDato($session, 'nombre_hijo', $raw);
                return true;

            case 'hora_inicio':
                $hora = $this->parseEventTime($text);
                if (!$hora) return false;
                if ($esSubtipoNinos && $subtipo !== 'HOCKEY') {
                    $h = (int) explode(':', $hora)[0];
                    if (!$this->validarHoraNinos($h, $session)) return false;
                    $this->saveDato($session, 'hora_inicio', $h);
                } else {
                    $this->saveDato($session, 'hora_inicio', $hora);
                }
                return true;

            case 'numero_personas':
                if (!ctype_digit($text) || (int)$text < 1 || (int)$text > 999) return false;
                $this->saveDato($session, 'numero_personas', (int)$text);
                return true;

            case 'nombre_responsable':
                $valorRespE = BotMessages::resolveOptionValue('EVT_NOMBRE_RESPONSABLE', $text, 'number');
                if ($valorRespE === null) return false;
                if ($valorRespE === 'mi_nombre') {
                    $nombre = Cliente::find($session->id_cliente)?->nombre_cliente ?? '';
                    $this->saveDato($session, 'nombre_responsable', $nombre);
                    return true;
                }
                return 'ask_custom_nombre';

            case 'nombre_responsable_custom':
                $this->saveDato($session, 'nombre_responsable', $text);
                return true;

            case 'mail_contacto':
                $esNo = $this->isNegacion($text);
                if (!$esNo && !$this->isValidEmail($text)) return false;
                $this->saveMailCliente($session, $esNo ? null : $text);
                return true;

            default:
                return false;
        }
    }

    private function validateAndSaveCambio(BotSession $session, string $campo, string $text): mixed
    {
        switch ($campo) {
            case 'fecha':
                if (in_array($text, ['1','2','3','4','5','6','7'])) {
                    $fecha = BotMessages::resolveFechaRestaurante($text);
                } else {
                    $parsed = $this->parseRestauranteDate($text);
                    if (!$parsed) return false;
                    $fecha = $parsed->format('d/m/y');
                }
                $carbonFechaC = Carbon::createFromFormat('d/m/y', $fecha);
                $esFutura = $carbonFechaC->diffInDays(Carbon::today(), false) < -7;
                $this->saveDato($session, 'fecha', $fecha);
                $this->saveDato($session, 'fecha_es_futura', $esFutura);
                return true;
            case 'hora':
                $esFinde = (bool) ($session->datos_parciales['es_finde'] ?? false);
                $hora = $esFinde ? $this->resolveHoraFinde($text) : $this->resolveHoraRestaurante($text);
                if (!$hora) return false;
                $this->saveDato($session, 'hora', $hora);
                return true;
            case 'sector':
                $upper       = strtoupper(trim($text));
                $sectorLabel = BotMessages::sectorRestaurante($upper);
                if (!$sectorLabel) return false;
                $datos       = $session->datos_parciales ?? [];
                $fecha       = $datos['fecha'] ?? '';
                $numPersonas = RestaurantCapacity::extractPersonas($datos['numero_personas'] ?? '');
                $sectorKey   = RestaurantCapacity::sectorKey($sectorLabel);
                $horaReserva = $datos['hora'] ?? null;
                if ($sectorKey !== null) {
                    if (!RestaurantCapacity::tieneCapacidad($sectorKey, $fecha, $numPersonas, $horaReserva)) {
                        return false;
                    }
                } elseif (!RestaurantCapacity::tieneCapacidadTotal($fecha, $numPersonas, $horaReserva)) {
                    return false;
                }
                $this->saveDato($session, 'sector', $sectorLabel);
                $this->saveDato($session, 'sector_key', $sectorKey);
                return true;
            case 'numero_personas':
                $personas = $this->resolvePersonasRestaurante($text);
                if (!$personas) return false;
                $rawNumC = preg_match('/^(\d+)/', trim($text), $mRawC) ? (int)$mRawC[1] : null;
                $this->saveDato($session, 'numero_personas', ($rawNumC !== null) ? "{$rawNumC} personas" : $personas);
                return true;
            case 'nombre_responsable':
                if (trim($text) === '') return false;
                $this->saveDato($session, 'nombre_responsable', trim($text));
                return true;
            case 'mail_contacto':
                if (!$this->isValidEmail($text)) return false;
                $this->saveMailCliente($session, $text);
                return true;
            default:
                return false;
        }
    }

    // ─── ESCALADO HUMANO ──────────────────────────────────────────────────────

    private function escalate(BotSession $session, string $motivo): array
    {
        Log::warning('[BOT][ESCALADO] Escalando a asesor humano', [
            'numero'       => $session->numero_contacto,
            'motivo'       => $motivo,
            'estado'       => $session->estado_actual,
            'rama'         => $session->rama_activa,
            'current_step' => $session->current_step,
            'datos'        => $session->datos_parciales,
        ]);

        $session->mergeEstado([
            'estado_previo_pausa' => $session->estado_actual,
            'estado_actual'       => 'PAUSADO',
            'motivo_pausa'        => $motivo,
            'timestamp_pausa'     => Carbon::now(),
            'contador_invalidos'  => 0,
            'unread_count'        => ($session->unread_count ?? 0) + 1,
        ]);

        $recipient = config('services.advisor.alert_email');
        if ($recipient) {
            try {
                Mail::to($recipient)->queue(new AdvisorAlertMail($session, $motivo));
            } catch (\Throwable) {
                // No bloquear el bot si el mail falla
            }
        }

        $msg = BotMessages::render('MSG_ESCALADO_HUMANO');
        if ($msg === '') {
            $msg = BotMessages::hardcodedDefault('MSG_ESCALADO_HUMANO')
                ?? "Entendido. En breve un asesor se va a comunicar con vos.\n\nEl asistente queda en pausa. Escribí *reactivar bot* para continuar sin esperar.";
        }
        return [$msg];
    }

    // ─── HELPERS ──────────────────────────────────────────────────────────────

    /**
     * Detecta una afirmación ("si") tolerando variantes con letras repetidas
     * (ej. "siii", "siiii") que corrigen automáticos de teclado suelen generar
     * cuando el usuario mantiene apretada la tecla o escribe con énfasis.
     */
    private function isAfirmacion(string $text): bool
    {
        $t = strtr(strtolower(trim($text)), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);
        if (preg_match('/^s+i+$/', $t)) return true;

        return in_array($t, ['confirmar', 'confirmo', 'confirmamos', 'yes', 'dale', 'ok', 'okay', 'correcto', 'exacto'], true);
    }

    /** Análogo a isAfirmacion() pero para negaciones ("no", "noo", "nooo"). */
    private function isNegacion(string $text): bool
    {
        $t = strtr(strtolower(trim($text)), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);

        return (bool) preg_match('/^n+o+$/', $t);
    }

    /**
     * Detecta saludos que no son un nombre real.
     * Cubre "Hola!!", "hola buen día", "Hola soy Juan", etc. — no solo match exacto.
     */
    private function pareceSaludoNoNombre(string $text): bool
    {
        $t = strtr(mb_strtolower(trim($text)), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);
        $t = preg_replace('/[!?¡¿.,;:]+/u', '', $t) ?? $t;
        $t = preg_replace('/\s+/u', ' ', trim($t)) ?? $t;

        if ($t === '') return true;

        $exactos = [
            'hola', 'holi', 'holis', 'buenas', 'buen dia', 'buenos dias',
            'buenas tardes', 'buenas noches', 'hi', 'hey', 'hello',
            'que tal', 'como estas', 'como va', 'todo bien',
        ];
        if (in_array($t, $exactos, true)) return true;

        // Empieza con saludo + resto corto (p.ej. "hola buen dia", "hola soy juan")
        if (preg_match('/^(hola+|holi+|holis|buenas|buen dia|buenos dias|buenas tardes|buenas noches|hi|hey|hello)\b/u', $t)) {
            // Si después del saludo solo hay ruido / presentación, no es un nombre limpio.
            $resto = trim(preg_replace('/^(hola+|holi+|holis|buenas|buen dia|buenos dias|buenas tardes|buenas noches|hi|hey|hello)\b/u', '', $t) ?? '');
            if ($resto === '') return true;
            if (preg_match('/^(buen[oa]s?\b|tardes|noches|dias|soy\b|me llamo\b|que tal|como estas|como va)/u', $resto)) {
                return true;
            }
            // "Hola Juan" → dejamos pasar Juan como nombre (resto de 1-3 palabras sin verbos de chat).
            if (str_word_count($resto) <= 3 && !preg_match('/\b(reserv|quiero|necesito|turno|mesa|hablar|asesor)\b/u', $resto)) {
                // Si es "hola <nombre>", tratar el resto como nombre: NO es solo saludo.
                return false;
            }
            return true;
        }

        return false;
    }

    /**
     * Corte de reservas same-day para sábado/domingo/feriado (orden de llegada).
     * Se evalúa al elegir fecha y de nuevo al confirmar, para no dejar pasar
     * a quien eligió "hoy" antes de las 11 y confirma después de las 11:30.
     *
     * @return string[]|null Mensajes de bloqueo, o null si puede seguir.
     */
    private function bloqueoOrdenLlegadaMismoDia(BotSession $session, Carbon $carbonFecha, bool $esFdS): ?array
    {
        if (!$esFdS || !$carbonFecha->isSameDay(Carbon::today())) {
            return null;
        }

        $ahoraMin = Carbon::now()->hour * 60 + Carbon::now()->minute;
        $corteMin = 11 * 60;       // 11:00
        $graceMin = 11 * 60 + 30;  // 11:30

        $bloquear = false;
        if ($ahoraMin >= $graceMin) {
            $bloquear = true;
        } elseif ($ahoraMin >= $corteMin) {
            $inicioTs = $session->datos_parciales['_inicio_flujo_ts'] ?? null;
            if ($inicioTs) {
                $inicioMin = (int) date('H', $inicioTs) * 60 + (int) date('i', $inicioTs);
            } else {
                $inicioMin = $ahoraMin;
            }
            $bloquear = $inicioMin >= $corteMin;
        }

        if (!$bloquear) {
            return null;
        }

        $session->mergeEstado([
            'estado_actual'   => 'INICIO',
            'current_step'    => null,
            'datos_parciales' => [],
            'rama_activa'     => null,
        ]);
        return $this->renderOne('MSG_RES_FINDE_ORDEN_LLEGADA');
    }

    private function handleInvalid(BotSession $session, \Closure $retryMsg): array
    {
        $contador = ($session->contador_invalidos ?? 0) + 1;
        $session->mergeEstado(['contador_invalidos' => $contador]);

        Log::warning('[BOT][INVALID] Entrada inválida', [
            'numero'       => $session->numero_contacto,
            'current_step' => $session->current_step,
            'estado'       => $session->estado_actual,
            'rama'         => $session->rama_activa,
            'intento'      => $contador,
        ]);

        if ($contador >= 3) {
            return $this->escalate($session, 'OPCIONES_INVALIDAS_REITERADAS');
        }

        return $this->filterMsgs(array_merge([BotMessages::render('MSG_OPCION_INVALIDA')], $retryMsg()));
    }

    private function nextStep(BotSession $session, string $step, string $msgId, array $vars = []): array
    {
        $this->pushHistory($session);
        $session->mergeEstado(['current_step' => $step, 'contador_invalidos' => 0]);
        $msg = BotMessages::render($msgId, $vars);
        if ($msg !== '') {
            return [$msg];
        }
        Log::info('[BOT][NEXT_STEP] Mensaje archivado, omitiendo paso', [
            'msgId' => $msgId, 'step' => $step, 'numero' => $session->numero_contacto,
        ]);
        return [];
    }

    private function saveDato(BotSession $session, string $key, mixed $value): void
    {
        $datos        = $session->datos_parciales ?? [];
        $datos[$key]  = $value;
        $session->datos_parciales = $datos;
        $session->save();
    }

    /** Guarda múltiples claves de datos_parciales en un solo UPDATE. */
    private function saveDatos(BotSession $session, array $newDatos): void
    {
        $session->datos_parciales = array_merge($session->datos_parciales ?? [], $newDatos);
        $session->save();
    }

    private function goToConfirmacion(BotSession $session): array
    {
        $this->pushHistory($session);
        $session->mergeEstado(['estado_actual' => 'CONFIRMACION', 'contador_invalidos' => 0]);
        return $this->filterMsgs([
            BotMessages::render('MSG_LINK_TYC'),
            $this->buildConfirmacionMsg($session),
        ]);
    }

    private function buildConfirmacionMsg(BotSession $session): string
    {
        $rama     = $session->rama_activa;
        $esFutura = $session->getDatos('fecha_es_futura', false);
        $resumen  = $this->buildResumen($session);

        if ($rama === 'RESTAURANTE') {
            $msgId = $esFutura ? 'MSG_RES_CONFIRMACION_FUTURA' : 'MSG_RES_CONFIRMACION';
        } else {
            // Para EVENTOS el presupuesto va en el resumen
            $msgId = 'MSG_CONFIRMACION';
        }

        return BotMessages::render($msgId, ['resumen' => $resumen]);
    }

    private function buildResumen(BotSession $session): string
    {
        $datos = $session->datos_parciales ?? [];
        $rama  = $session->rama_activa;
        $lines = [];

        if ($rama === 'RESTAURANTE') {
            if (!empty($datos['fecha']))             $lines[] = "📅 Fecha: {$datos['fecha']}";
            if (!empty($datos['hora']))              $lines[] = "🕐 Horario: {$datos['hora']}";
            if (!empty($datos['numero_personas']))   $lines[] = "👥 Personas: {$datos['numero_personas']}";
            if (!empty($datos['sector']))            $lines[] = "🪑 Sector: {$datos['sector']}";
            if (!empty($datos['nombre_responsable']))$lines[] = "👤 Responsable: {$datos['nombre_responsable']}";
            if (!empty($datos['mail_contacto']))     $lines[] = "📧 Mail: {$datos['mail_contacto']}";
        } elseif ($rama === 'EVENTOS') {
            $subtipo = $session->subtipo_activo;
            if (!empty($datos['tipo_evento']))       $lines[] = "🎉 Tipo: {$datos['tipo_evento']}";
            if (!empty($datos['fecha']))             $lines[] = "📅 Fecha: {$datos['fecha']}";
            if (!empty($datos['hora_inicio']))       $lines[] = "🕐 Hora inicio: {$datos['hora_inicio']}";

            $esSubtipoNinos = in_array($subtipo, ['NINOS', 'FUTBOL', 'PADEL', 'HOCKEY'], true);

            if ($esSubtipoNinos) {
                if (!empty($datos['nombre_hijo']))       $lines[] = "🎂 Festejado/a: {$datos['nombre_hijo']}";
                if (!empty($datos['colegio']))           $lines[] = "🏫 Colegio: {$datos['colegio']}";
                if ($subtipo === 'FUTBOL' && !empty($datos['modalidad'])) {
                    $lines[] = "⚽ Modalidad: " . BotMessages::modalidadLabel($datos['modalidad']);
                }
                if (!empty($datos['numero_ninos']))      $lines[] = "👦 Chicos: {$datos['numero_ninos']}";
                if (!empty($datos['menu_preferido']))    $lines[] = "🍕 Menú chicos: {$datos['menu_preferido']}";
                if (isset($datos['numero_adultos']))     $lines[] = "🧑 Adultos: {$datos['numero_adultos']}";
                if (!empty($datos['menu_adultos'])) {
                    $tipoKey = $datos['menu_adultos_tipo'] ?? null;
                    $tipoStr = $tipoKey ? ' — ' . BotMessages::menuAdultosLabel($tipoKey) : '';
                    $lines[] = "🍽️ Menú adultos: {$datos['menu_adultos']}{$tipoStr}";
                }

                // Adicionales
                $ids  = $datos['alimentos_adicionales'] ?? [];
                $qtys = $datos['adicionales_qtys'] ?? [];
                foreach ($ids as $id) {
                    $qty     = $qtys[$id] ?? '?';
                    $lines[] = "➕ " . BotMessages::adicionalLabel((int)$id) . ": x{$qty}";
                }

                if (!empty($datos['necesidades_especiales'])) {
                    $lines[] = "⚠️ Necesidades especiales: {$datos['necesidades_especiales']}";
                }
                if (!empty($datos['extras_texto']) && strtolower($datos['extras_texto']) !== 'ninguno') {
                    $lines[] = "📝 Extras: {$datos['extras_texto']}";
                }
            } else {
                if (!empty($datos['numero_personas'])) $lines[] = "👥 Personas: {$datos['numero_personas']}";
            }

            if (!empty($datos['mail_contacto']))       $lines[] = "📧 Mail: {$datos['mail_contacto']}";
            if (!empty($datos['nombre_responsable']))  $lines[] = "👤 Responsable: {$datos['nombre_responsable']}";

            // Presupuesto para FUTBOL/NINOS/PADEL
            if (in_array($subtipo, ['NINOS', 'FUTBOL', 'PADEL'], true)) {
                $ppto = $this->calcularPresupuesto($session);
                if ($ppto['total'] > 0) {
                    $lines[] = "";
                    $lines[] = "💰 *Presupuesto estimado:*";
                    foreach ($ppto['detalle'] as $linea) {
                        $lines[] = $linea;
                    }
                    if ($ppto['recargo_feriado'] > 0) {
                        $lines[] = "⚠️ Recargo feriado (×1.30): $" . number_format($ppto['recargo_feriado'], 0, ',', '.');
                    }
                    $lines[] = "─────────────────";
                    $lines[] = "*TOTAL ESTIMADO: $" . number_format($ppto['total'], 0, ',', '.') . "*";
                }
            } elseif (($datos['es_feriado'] ?? 2) === 1) {
                $lines[] = "";
                $lines[] = "⚠️ *Fecha feriado: se aplicará un recargo del 30% sobre el costo del evento.*";
            }
        }

        return implode("\n", $lines);
    }

    private function calcularPresupuesto(BotSession $session): array
    {
        $subtipo = $session->subtipo_activo;
        $empty   = ['total' => 0, 'detalle' => [], 'recargo_feriado' => 0];

        if (!in_array($subtipo, ['NINOS', 'FUTBOL', 'PADEL'], true)) return $empty;

        $datos         = $session->datos_parciales ?? [];
        $esFeriado     = ($datos['es_feriado'] ?? 2) === 1;
        $menuAdultosQty  = (int)($datos['menu_adultos'] ?? 0);
        $menuAdultosTipo = $datos['menu_adultos_tipo'] ?? null;
        $ids           = $datos['alimentos_adicionales'] ?? [];
        $qtys          = $datos['adicionales_qtys'] ?? [];

        $pMenuAdulto = $menuAdultosTipo
            ? CostoEvento::precio(BotMessages::menuAdultosConcepto($menuAdultosTipo))
            : CostoEvento::precio('menu_adulto_parrillada');

        $subtMenuAdults  = $menuAdultosQty * $pMenuAdulto;

        $subtAdicionales = 0;
        $detAdicionales  = [];
        foreach ($ids as $id) {
            $qty      = (int)($qtys[$id] ?? 0);
            $precio   = CostoEvento::precio(BotMessages::adicionalConcepto((int)$id));
            $sub      = $qty * $precio;
            $subtAdicionales += $sub;
            $detAdicionales[] = BotMessages::adicionalLabel((int)$id) . " x{$qty}: $" . number_format($sub, 0, ',', '.');
        }

        if ($subtipo === 'PADEL') {
            $ninos    = (int)($datos['numero_ninos'] ?? 0);
            $canchas  = (int)($datos['num_canchas'] ?? max(1, (int)ceil($ninos / 4)));
            $horaInt  = is_int($datos['hora_inicio'] ?? null)
                ? (int)$datos['hora_inicio']
                : (int)explode(':', (string)($datos['hora_inicio'] ?? '8:00'))[0];
            $esNoche  = $horaInt >= 20;
            $pCancha  = CostoEvento::precio('padel_cancha');
            $pCoord   = $esNoche
                ? CostoEvento::precio('padel_coordinador_noche')
                : CostoEvento::precio('padel_coordinador');
            $pMenuNin = CostoEvento::precio('padel_menu_juvenil');

            $subtMenuNinos = $ninos * $pMenuNin;
            $subtCanchas   = $canchas * $pCancha;
            $subtCoords    = $canchas * $pCoord;

            $subtotal = $subtMenuNinos + $subtCanchas + $subtCoords + $subtMenuAdults + $subtAdicionales;
            $recargo  = $esFeriado ? $subtotal * 0.30 : 0;
            $total    = $subtotal + $recargo;

            $detalle = [
                "Menú juvenil pádel × {$ninos}: $" . number_format($subtMenuNinos, 0, ',', '.'),
                "Canchas × {$canchas}: $" . number_format($subtCanchas, 0, ',', '.'),
                "Coordinadores × {$canchas}: $" . number_format($subtCoords, 0, ',', '.'),
            ];
            if ($menuAdultosQty > 0) {
                $detalle[] = "Menú adultos × {$menuAdultosQty}: $" . number_format($subtMenuAdults, 0, ',', '.');
            }
            $detalle = array_merge($detalle, $detAdicionales);

            return compact('subtotal', 'recargo', 'total', 'detalle') + ['recargo_feriado' => $recargo];
        }

        // FUTBOL / NINOS
        $ninos         = (int)($datos['numero_ninos'] ?? 0);
        $canchas       = (int)($datos['num_canchas'] ?? 1);
        $coordinadores = (int)($datos['num_coordinadores'] ?? 2);

        $pMenuNinos = CostoEvento::precio('menu_ninos');
        $pCancha    = CostoEvento::precio('cancha');
        $pCoord     = CostoEvento::precio('coordinador');

        $subtMenuNinos = $ninos * $pMenuNinos;
        $subtCanchas   = $canchas * $pCancha;
        $subtCoords    = $coordinadores * $pCoord;

        $subtotal = $subtMenuNinos + $subtCanchas + $subtCoords + $subtMenuAdults + $subtAdicionales;
        $recargo  = $esFeriado ? $subtotal * 0.30 : 0;
        $total    = $subtotal + $recargo;

        $detalle = [
            "Menú niños × {$ninos}: $" . number_format($subtMenuNinos, 0, ',', '.'),
            "Canchas × {$canchas}: $" . number_format($subtCanchas, 0, ',', '.'),
            "Coordinadores × {$coordinadores}: $" . number_format($subtCoords, 0, ',', '.'),
        ];
        if ($menuAdultosQty > 0) {
            $detalle[] = "Menú adultos × {$menuAdultosQty}: $" . number_format($subtMenuAdults, 0, ',', '.');
        }
        $detalle = array_merge($detalle, $detAdicionales);

        return compact('subtotal', 'recargo', 'total', 'detalle') + ['recargo_feriado' => $recargo];
    }

    private function calcularCanchasCoordinadores(int $ninos): array
    {
        return match(true) {
            $ninos <= 20 => [1, 2],
            $ninos <= 40 => [2, 4],
            default      => [3, 6],
        };
    }

    /**
     * Si el cliente ya tiene mail, muestra MSG_CONFIRMAR_MAIL para que confirme o cambie.
     * Si no tiene, muestra el mensaje de pedir mail ($mailMsgId).
     */
    private function skipMailIfKnown(BotSession $session, string $mailMsgId, ?callable $advance = null): array
    {
        $email = Cliente::find($session->id_cliente)?->mail_contacto;
        if ($email) {
            $confirmMsg = BotMessages::render('MSG_CONFIRMAR_MAIL', ['mail' => $email]);
            if ($confirmMsg === '' && $advance !== null) {
                $this->saveMailCliente($session, $email);
                return $advance();
            }
            $this->saveDato($session, '_mail_conocido', $email);
            return $this->nextStep($session, 'mail_contacto', 'MSG_CONFIRMAR_MAIL', ['mail' => $email]);
        }
        if (BotMessages::isArchived($mailMsgId) && $advance !== null) {
            return $advance();
        }
        return $this->nextStep($session, 'mail_contacto', $mailMsgId);
    }

    /**
     * Maneja el paso mail_contacto para los tres flujos.
     * Si hay un _mail_conocido guardado: acepta SI para confirmarlo o un nuevo mail para reemplazarlo.
     * $noAllowed = true habilita "no" para omitir mail (eventos).
     */
    private function handleMailStep(BotSession $session, string $text, callable $advance, bool $noAllowed = false): array
    {
        $datos        = $session->datos_parciales ?? [];
        $mailConocido = $datos['_mail_conocido'] ?? null;

        if ($mailConocido && $this->isAfirmacion($text)) {
            $this->saveDato($session, '_mail_conocido', null);
            $this->saveMailCliente($session, $mailConocido);
            return $advance();
        }

        if ($noAllowed && $this->isNegacion($text)) {
            $this->saveDato($session, '_mail_conocido', null);
            $this->saveMailCliente($session, null);
            return $advance();
        }

        if ($this->isValidEmail($text)) {
            $this->saveDato($session, '_mail_conocido', null);
            $this->saveMailCliente($session, $text);
            return $advance();
        }

        $errorMsg = $mailConocido
            ? BotMessages::render('MSG_CONFIRMAR_MAIL', ['mail' => $mailConocido])
            : '';
        if ($errorMsg === '') {
            $errorMsg = BotMessages::render('MSG_RES_MAIL_INVALIDO');
        }
        return $this->handleInvalid($session, fn () => [$errorMsg]);
    }

    /** Guarda el mail en datos_parciales Y en el perfil del cliente. */
    private function saveMailCliente(BotSession $session, ?string $mail): void
    {
        $this->saveDato($session, 'mail_contacto', $mail);
        if ($mail) {
            Cliente::find($session->id_cliente)?->update(['mail_contacto' => $mail]);
        }
    }

    private function isValidEmail(string $email): bool
    {
        return filter_var(trim($email), FILTER_VALIDATE_EMAIL) !== false;
    }

    private function pushHistory(BotSession $session): void
    {
        $datos     = $session->datos_parciales ?? [];
        $snapshot  = [
            'estado_actual'  => $session->estado_actual,
            'rama_activa'    => $session->rama_activa,
            'subtipo_activo' => $session->subtipo_activo,
            'current_step'   => $session->current_step,
            'datos'          => array_filter($datos, fn($k) => !str_starts_with((string)$k, '_'), ARRAY_FILTER_USE_KEY),
        ];
        $history   = $datos['_step_history'] ?? [];
        $history[] = $snapshot;
        if (count($history) > 15) {
            $history = array_slice($history, -15);
        }
        $this->saveDato($session, '_step_history', $history);
    }

    private function popHistory(BotSession $session): ?array
    {
        $datos   = $session->datos_parciales ?? [];
        $history = $datos['_step_history'] ?? [];
        if (empty($history)) return null;
        $snapshot = array_pop($history);
        $this->saveDato($session, '_step_history', $history);
        return $snapshot;
    }

    private function handleBack(BotSession $session): array
    {
        $estado = $session->estado_actual;

        if ($estado === 'COMPLETADO') {
            // Deportes no genera reserva — volver al menú directamente
            if ($session->rama_activa === 'DEPORTES') {
                $session->mergeEstado([
                    'estado_actual'      => 'MENU_PRINCIPAL',
                    'rama_activa'        => null,
                    'datos_parciales'    => [],
                    'contador_invalidos' => 0,
                ]);
                $nombre = Cliente::find($session->id_cliente)?->nombre_cliente ?? 'cliente';
                return $this->renderOne('MSG_BIENVENIDA_CONOCIDO', ['nombre' => $nombre]);
            }
            return $this->renderOne('MSG_VOLVER_CONFIRMADA');
        }

        if ($estado === 'CAMBIANDO_DATO') {
            $this->saveDato($session, 'cambiando_paso', null);
            $session->mergeEstado(['estado_actual' => 'CONFIRMACION', 'contador_invalidos' => 0]);
            return [$this->buildConfirmacionMsg($session)];
        }

        if ($estado === 'CANCELANDO_RESERVA') {
            $session->mergeEstado(['estado_actual' => 'MENU_PRINCIPAL', 'current_step' => null, 'contador_invalidos' => 0]);
            $nombre = Cliente::find($session->id_cliente)?->nombre_cliente ?? 'cliente';
            return $this->renderOne('MSG_BIENVENIDA_CONOCIDO', ['nombre' => $nombre]);
        }

        $snapshot = $this->popHistory($session);

        if (!$snapshot) {
            $session->mergeEstado([
                'estado_actual'      => 'MENU_PRINCIPAL',
                'rama_activa'        => null,
                'subtipo_activo'     => null,
                'current_step'       => null,
                'datos_parciales'    => [],
                'contador_invalidos' => 0,
            ]);
            $nombre = Cliente::find($session->id_cliente)?->nombre_cliente ?? 'cliente';
            return $this->renderOne('MSG_BIENVENIDA_CONOCIDO', ['nombre' => $nombre]);
        }

        // Restaurar snapshot y preservar historial actualizado
        $datos                  = $snapshot['datos'];
        $currentDatos           = $session->datos_parciales ?? [];
        $datos['_step_history'] = $currentDatos['_step_history'] ?? [];

        $session->mergeEstado([
            'estado_actual'      => $snapshot['estado_actual'],
            'rama_activa'        => $snapshot['rama_activa'],
            'subtipo_activo'     => $snapshot['subtipo_activo'],
            'current_step'       => $snapshot['current_step'],
            'datos_parciales'    => $datos,
            'contador_invalidos' => 0,
        ]);

        return $this->getMessageForStep($session);
    }

    private function handleSalir(BotSession $session): array
    {
        $session->mergeEstado([
            'estado_actual'      => 'INICIO',
            'rama_activa'        => null,
            'subtipo_activo'     => null,
            'current_step'       => null,
            'datos_parciales'    => [],
            'contador_invalidos' => 0,
        ]);
        return $this->renderOne('MSG_DESPEDIDA');
    }

    // Responde al botón INFO del template de recordatorio: muestra datos de la reserva más reciente.
    private function handleTemplateInfo(BotSession $session): array
    {
        $cliente = Cliente::find($session->id_cliente);
        if (!$cliente) {
            return ["No encontramos una reserva activa asociada a tu número. ¿Querés hacer una nueva? Escribinos y te ayudamos."];
        }

        $reserva = Reserva::where('id_cliente', $cliente->id)
            ->whereIn('estado_reserva', ['CONFIRMADA', 'PENDIENTE_CONFIRMACION'])
            ->latest()
            ->first();

        if (!$reserva) {
            return ["No encontramos una reserva activa para tu número. Si creés que es un error, respondé este mensaje y te asistimos."];
        }

        $datos = $reserva->datos ?? [];
        $rama  = $reserva->rama_servicio;
        $lines = ["📋 *Datos de tu reserva:*\n"];

        if ($rama === 'RESTAURANTE') {
            if (!empty($datos['fecha']))              $lines[] = "📅 Fecha: {$datos['fecha']}";
            if (!empty($datos['hora']))               $lines[] = "🕐 Horario: {$datos['hora']}";
            if (!empty($datos['numero_personas']))    $lines[] = "👥 Personas: {$datos['numero_personas']}";
            if (!empty($datos['sector']))             $lines[] = "🪑 Sector: {$datos['sector']}";
            if (!empty($datos['nombre_responsable'])) $lines[] = "👤 Responsable: {$datos['nombre_responsable']}";
        } elseif ($rama === 'EVENTOS') {
            if (!empty($datos['tipo_evento']))        $lines[] = "🎉 Tipo: {$datos['tipo_evento']}";
            if (!empty($datos['fecha']))              $lines[] = "📅 Fecha: {$datos['fecha']}";
            if (!empty($datos['hora_inicio']))        $lines[] = "🕐 Hora inicio: {$datos['hora_inicio']}";
            if (!empty($datos['nombre_hijo']))        $lines[] = "🎂 Festejado/a: {$datos['nombre_hijo']}";
            if (!empty($datos['numero_ninos']))       $lines[] = "👦 Chicos: {$datos['numero_ninos']}";
            if (isset($datos['numero_adultos']))      $lines[] = "🧑 Adultos: {$datos['numero_adultos']}";
        }

        $estadoLabel = $reserva->estado_reserva === 'CONFIRMADA' ? '✅ Confirmada' : '⏳ Pendiente de confirmación';
        $lines[] = "\nEstado: {$estadoLabel}";
        $lines[] = "\nSi necesitás modificar algo, respondé este mensaje y un asesor te va a ayudar.";

        return [implode("\n", $lines)];
    }

    // Responde al botón CANCELAR del template de recordatorio: cancela la reserva más reciente.
    private function handleTemplateCancelar(BotSession $session): array
    {
        $cliente = Cliente::find($session->id_cliente);
        if (!$cliente) {
            return ["No encontramos una reserva activa para cancelar. Si necesitás ayuda, escribinos."];
        }

        $reserva = Reserva::where('id_cliente', $cliente->id)
            ->whereIn('estado_reserva', ['CONFIRMADA', 'PENDIENTE_CONFIRMACION'])
            ->latest()
            ->first();

        if (!$reserva) {
            return ["No encontramos una reserva activa para cancelar. Si creés que es un error, respondé este mensaje y te asistimos."];
        }

        $reserva->update(['estado_reserva' => 'CANCELADA']);

        $datos = $reserva->datos ?? [];
        $fecha = $datos['fecha'] ?? '';
        $tipo  = $reserva->rama_servicio === 'EVENTOS'
            ? ($datos['tipo_evento'] ?? 'evento')
            : 'reserva';

        return [
            "✅ Tu *{$tipo}*" . ($fecha ? " del {$fecha}" : '') . " fue cancelada correctamente.\n\nSi fue un error o querés reprogramar, respondé este mensaje y un asesor te va a ayudar. ¡Hasta pronto! 🌿",
        ];
    }

    private function getMessageForStep(BotSession $session): array
    {
        $rama    = $session->rama_activa;
        $subtipo = $session->subtipo_activo;
        $step    = $session->current_step;
        $datos   = $session->datos_parciales ?? [];

        if ($rama === 'EVENTOS' && $step === 'tipo_evento') {
            return $this->renderOne('MSG_EVT_01');
        }

        if ($rama === 'RESTAURANTE') {
            $esFinde = (bool) ($datos['es_finde'] ?? false);
            $msgMap = [
                'fecha'          => fn() => [BotMessages::render('MSG_RES_01')],
                'hora'           => fn() => [BotMessages::render($esFinde ? 'MSG_RES_FINDE_TURNOS' : 'MSG_RES_02')],
                'numero_personas'=> fn() => [BotMessages::render('MSG_RES_03')],
                'sector'         => fn() => [$this->buildSectorMsg($session)],
                'mail_contacto'  => fn() => $this->getMailMessages($session, 'MSG_RES_06'),
            ];
            return $this->filterMsgs(($msgMap[$step] ?? fn() => $this->escalate($session, 'SOLICITUD_CLIENTE'))());
        }

        if ($rama === 'EVENTOS') {
            if (in_array($subtipo, ['NINOS', 'FUTBOL', 'PADEL'], true)) {
                if (str_starts_with((string)$step, 'adicional_qty_')) {
                    $itemId = (int)substr((string)$step, strlen('adicional_qty_'));
                    return $this->filterMsgs([BotMessages::render('MSG_EVT_ADICIONAL_QTY', ['item_name' => BotMessages::adicionalLabel($itemId)])]);
                }
                $menuPrefMsg = $subtipo === 'PADEL' ? 'MSG_EVT_MENU_PADEL' : 'MSG_EVT_MENU';
                $horaMsg     = fn() => [BotMessages::render('MSG_EVT_03_ENTERO', ['rango_horario' => $this->getRangoHorarioNinos($session)])];
                $msgMap = [
                    'modalidad'                 => fn() => [BotMessages::render('MSG_EVT_MODALIDAD')],
                    'fecha'                     => fn() => [BotMessages::render('MSG_EVT_02')],
                    'hora_inicio'               => $horaMsg,
                    'nombre_hijo'               => fn() => [BotMessages::render('MSG_EVT_NOMBRE_HIJO')],
                    'colegio'                   => fn() => [BotMessages::render('MSG_EVT_COLEGIO')],
                    'numero_ninos'              => fn() => [BotMessages::render('MSG_EVT_05')],
                    'menu_preferido'            => fn() => [BotMessages::render($menuPrefMsg)],
                    'numero_adultos'            => fn() => [BotMessages::render('MSG_EVT_ADULTOS')],
                    'menu_adultos'              => fn() => [BotMessages::render('MSG_EVT_MENU_ADULTOS', [
                        'numero_adultos' => $datos['numero_adultos'] ?? '?',
                    ])],
                    'menu_adultos_tipo'         => fn() => [BotMessages::render('MSG_EVT_MENU_ADULTOS_TIPO')],
                    'alimentos_adicionales'     => fn() => [BotMessages::render('MSG_EVT_ADICIONALES')],
                    'necesidades_especiales'    => fn() => [BotMessages::render('MSG_EVT_NECESIDADES_ESPECIALES')],
                    'extras_texto'              => fn() => [BotMessages::render('MSG_EVT_EXTRAS')],
                    'mail_contacto'             => fn() => $this->getMailMessages($session, 'MSG_EVT_MAIL'),
                    'nombre_responsable'        => fn() => [BotMessages::render('MSG_EVT_07')],
                    'nombre_responsable_custom' => fn() => [BotMessages::render('MSG_EVT_07_CUSTOM')],
                ];
                return $this->filterMsgs(($msgMap[$step] ?? fn() => $this->escalate($session, 'SOLICITUD_CLIENTE'))());
            }

            if ($subtipo === 'HOCKEY') {
                $msgMap = [
                    'fecha'                     => fn() => [BotMessages::render('MSG_EVT_02')],
                    'hora_inicio'               => fn() => [BotMessages::render('MSG_EVT_03_HHMM')],
                    'nombre_hijo'               => fn() => [BotMessages::render('MSG_EVT_NOMBRE_HIJO')],
                    'colegio'                   => fn() => [BotMessages::render('MSG_EVT_COLEGIO')],
                    'numero_ninos'              => fn() => [BotMessages::render('MSG_EVT_05')],
                    'necesidades_especiales'    => fn() => [BotMessages::render('MSG_EVT_NECESIDADES_ESPECIALES')],
                    'extras_texto'              => fn() => [BotMessages::render('MSG_EVT_EXTRAS')],
                    'mail_contacto'             => fn() => $this->getMailMessages($session, 'MSG_EVT_MAIL'),
                    'nombre_responsable'        => fn() => [BotMessages::render('MSG_EVT_07')],
                    'nombre_responsable_custom' => fn() => [BotMessages::render('MSG_EVT_07_CUSTOM')],
                ];
                return $this->filterMsgs(($msgMap[$step] ?? fn() => $this->escalate($session, 'SOLICITUD_CLIENTE'))());
            }

            $msgMap = [
                'fecha'                     => fn() => [BotMessages::render('MSG_EVT_02')],
                'hora_inicio'               => fn() => [BotMessages::render('MSG_EVT_03_HHMM')],
                'numero_personas'           => fn() => [BotMessages::render('MSG_EVT_PERSONAS')],
                'nombre_responsable'        => fn() => [BotMessages::render('MSG_EVT_07')],
                'nombre_responsable_custom' => fn() => [BotMessages::render('MSG_EVT_07_CUSTOM')],
                'mail_contacto'             => fn() => $this->getMailMessages($session, 'MSG_EVT_MAIL'),
            ];
            return $this->filterMsgs(($msgMap[$step] ?? fn() => $this->escalate($session, 'SOLICITUD_CLIENTE'))());
        }

        $nombre = Cliente::find($session->id_cliente)?->nombre_cliente ?? 'cliente';
        return $this->renderOne('MSG_BIENVENIDA_CONOCIDO', ['nombre' => $nombre]);
    }

    private function getMailMessages(BotSession $session, string $fallbackMsgId): array
    {
        $datos        = $session->datos_parciales ?? [];
        $mailConocido = $datos['_mail_conocido'] ?? null;
        if (!$mailConocido) {
            $mailConocido = Cliente::find($session->id_cliente)?->mail_contacto;
            if ($mailConocido) {
                $this->saveDato($session, '_mail_conocido', $mailConocido);
            }
        }
        if ($mailConocido) {
            $confirmMsg = BotMessages::render('MSG_CONFIRMAR_MAIL', ['mail' => $mailConocido]);
            if ($confirmMsg !== '') {
                return [$confirmMsg];
            }
            $this->saveDato($session, '_mail_conocido', null);
        }
        return $this->filterMsgs([BotMessages::render($fallbackMsgId)]);
    }

    /**
     * Mapea texto libre a posición del menú principal (0=deportes, 1=restaurante, 2=eventos).
     * Devuelve null si no hay coincidencia.
     */
    private function resolveMenuAlias(string $text): ?string
    {
        $lower = strtolower(trim($text));

        $aliases = [
            'deportes'    => ['deporte', 'deportes', 'cancha', 'canchas', 'futbol', 'fútbol', 'padel', 'pádel', 'tenis', 'sport', 'sports'],
            'restaurante' => ['restaurante', 'restaurantes', 'mesa', 'comer', 'almorzar', 'cenar', 'comida'],
            'eventos'     => ['evento', 'eventos', 'cumpleaños', 'cumpleanos', 'fiesta', 'fiestas', 'cumple', 'birthday'],
        ];

        foreach ($aliases as $value => $words) {
            foreach ($words as $word) {
                if ($lower === $word || str_contains($lower, $word)) {
                    return $value;
                }
            }
        }

        return null;
    }

    private function resolveTipoEventoAlias(string $text): ?string
    {
        $lower = strtolower(trim($text));

        $aliases = [
            'privado'      => ['privado', 'evento privado', 'asesor'],
            'futbol'       => ['futbol', 'fútbol', 'soccer', 'niños', 'ninos', 'chicos', 'kids', 'infantil'],
            'padel'        => ['padel', 'pádel', 'tenis'],
            'hockey'       => ['hockey'],
            'adolescentes' => ['adolescentes', 'adolescente', 'jovenes', 'jóvenes', 'teen', 'teens'],
            'adultos'      => ['adultos', 'adulto', 'grande', 'grandes', 'mayores'],
        ];

        foreach ($aliases as $value => $words) {
            foreach ($words as $word) {
                if ($lower === $word || str_contains($lower, $word)) {
                    return $value;
                }
            }
        }

        return null;
    }

    private function getRangoHorarioNinos(BotSession $session): string
    {
        return '8 a 23 hs';
    }

    /**
     * Resuelve la opción de personas para restaurante.
     * Acepta letra directa (A-E), número suelto (2), o texto libre ("2 personas").
     */
    private function resolvePersonasRestaurante(string $text): ?string
    {
        if (preg_match('/(\d+)/', trim($text), $m)) {
            $n = (int)$m[1];
            return $n >= 1 ? (string)$n : null;
        }
        return null;
    }

    /**
     * Resuelve la opción de hora para restaurante.
     * Acepta la letra de la opción vigente en MSG_RES_02 (cualquiera sea su texto actual)
     * o cualquier horario en texto libre ("20hs", "20", "20:00", "8pm") dentro del rango de
     * atención configurado en RestaurantConfig — no depende de que el horario tipeado
     * coincida con uno de los turnos listados en el mensaje, así el club puede cambiar
     * los turnos sugeridos (o simplificar el mensaje) sin romper la validación.
     */
    private function resolveHoraRestaurante(string $text): ?string
    {
        $direct = BotMessages::resolveOption('MSG_RES_02', $text);
        if ($direct) return $this->extractHoraDeLabel($direct) ?? $direct;

        $parsed = $this->parseEventTime($text);
        if (!$parsed) return null;

        [$h, $m] = array_map('intval', explode(':', $parsed));
        $config  = \App\Models\RestaurantConfig::get();
        if ($h < $config->reserva_hora_desde || $h > $config->reserva_hora_hasta) return null;
        if ($h === $config->reserva_hora_hasta && $m > 0) return null;

        return $parsed;
    }

    /** Extrae "HH:MM" de un label de opción de horario (ej. "Turno noche 1: 20 hs" → "20:00"). */
    private function extractHoraDeLabel(string $label): ?string
    {
        if (preg_match('/(\d{1,2})[.,:](\d{2})\s*hs/i', $label, $m)) {
            return sprintf('%02d:%02d', (int)$m[1], (int)$m[2]);
        }
        if (preg_match('/(\d{1,2})\s*hs/i', $label, $m)) {
            return sprintf('%02d:00', (int)$m[1]);
        }
        return null;
    }

    private function isCancelOrModifyText(string $text): bool
    {
        $lower = strtr(strtolower(trim($text)), ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ñ'=>'n']);
        $keywords = ['cancelar','cancelacion','cancel','modificar','modificacion','cambiar','cambio','cambios','anular','anulacion','baja','asesor','persona'];
        foreach ($keywords as $kw) {
            if ($lower === $kw || str_contains($lower, $kw)) return true;
        }
        return false;
    }

    /**
     * Parsea lenguaje natural de fecha para el restaurante.
     * Acepta: hoy, mañana, lunes, el jueves, jueves 14, jueves 14/05, jueves 14-05, 14/05, 14/05/26, etc.
     */
    private function parseRestauranteDate(string $text): ?Carbon
    {
        $lower = strtr(strtolower(trim($text)), ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ñ'=>'n']);

        if ($lower === 'hoy')    return Carbon::today();
        if (in_array($lower, ['manana', 'mañana'], true)) return Carbon::tomorrow();
        if (in_array($lower, ['pasado manana', 'pasado mañana'], true)) return Carbon::today()->addDays(2);

        $dayMap = [
            'lunes'     => Carbon::MONDAY,
            'martes'    => Carbon::TUESDAY,
            'miercoles' => Carbon::WEDNESDAY,
            'jueves'    => Carbon::THURSDAY,
            'viernes'   => Carbon::FRIDAY,
            'sabado'    => Carbon::SATURDAY,
            'domingo'   => Carbon::SUNDAY,
        ];

        $normalized = preg_replace('/[-.]/', '/', $lower);
        $normalized = preg_replace('/^(el|los|la|las|este|esta|proximo|próximo)\s+/', '', $normalized);

        $dayOfWeek = null;
        foreach ($dayMap as $name => $dow) {
            if ($normalized === $name || str_starts_with($normalized, $name . ' ')) {
                $dayOfWeek = $dow;
                $normalized = trim(substr($normalized, strlen($name)));
                break;
            }
        }

        if ($normalized !== '') {
            // dd/mm/yyyy (año 4 dígitos)
            if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $normalized, $m)) {
                try {
                    $date = Carbon::createFromFormat('d/m/Y',
                        str_pad($m[1],2,'0',STR_PAD_LEFT).'/'.str_pad($m[2],2,'0',STR_PAD_LEFT).'/'.$m[3]
                    )->startOfDay();
                    return $date->lt(Carbon::today()) ? null : $date;
                } catch (\Throwable) { return null; }
            }
            // dd/mm/yy
            if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{2})$/', $normalized, $m)) {
                try {
                    $date = Carbon::createFromFormat('d/m/y',
                        str_pad($m[1],2,'0',STR_PAD_LEFT).'/'.str_pad($m[2],2,'0',STR_PAD_LEFT).'/'.$m[3]
                    )->startOfDay();
                    return $date->lt(Carbon::today()) ? null : $date;
                } catch (\Throwable) { return null; }
            }
            // dd/mm
            if (preg_match('/^(\d{1,2})\/(\d{1,2})$/', $normalized, $m)) {
                try {
                    $date = Carbon::createFromFormat('d/m/Y',
                        str_pad($m[1], 2, '0', STR_PAD_LEFT) . '/' .
                        str_pad($m[2], 2, '0', STR_PAD_LEFT) . '/' .
                        now()->year
                    )->startOfDay();
                    if ($date->lt(Carbon::today()) && now()->month >= 11) $date->addYear();
                    return $date;
                } catch (\Throwable) { return null; }
            }
            // "jueves 14" — día del mes con nombre de día conocido
            if ($dayOfWeek !== null && preg_match('/^(\d{1,2})$/', $normalized, $m)) {
                $day = (int)$m[1];
                if ($day < 1 || $day > 31) return null;
                $date = Carbon::today()->copy();
                for ($i = 0; $i < 400; $i++, $date->addDay()) {
                    if ($date->dayOfWeek === $dayOfWeek && $date->day === $day) {
                        return $date->gte(Carbon::today()) ? $date->copy() : null;
                    }
                }
                return null;
            }
            return null;
        }

        // Solo nombre de día: próxima ocurrencia (incluyendo hoy)
        if ($dayOfWeek !== null) {
            $today = Carbon::today();
            if ($today->dayOfWeek === $dayOfWeek) return $today;
            return $today->next($dayOfWeek)->startOfDay();
        }

        return null;
    }

    private function validarHoraNinos(int $hora, BotSession $session): bool
    {
        return $hora >= 8 && $hora <= 23;
    }

    /** Resuelve hora para fines de semana: solo acepta 12:00 o 14:00. */
    private function resolveHoraFinde(string $text): ?string
    {
        $direct = BotMessages::resolveOption('MSG_RES_FINDE_TURNOS', $text);
        if ($direct) {
            if (preg_match('/(\d{1,2}):(\d{2})\s*hs/i', $direct, $m)) {
                return sprintf('%02d:%02d', (int)$m[1], (int)$m[2]);
            }
            if (preg_match('/(\d{1,2})\s*hs/i', $direct, $m)) {
                return sprintf('%02d:00', (int)$m[1]);
            }
        }

        $parsed = $this->parseEventTime($text);
        if (!$parsed) return null;

        [$h, $m] = array_map('intval', explode(':', $parsed));
        if ($h === 12 && $m === 0) return '12:00';
        if ($h === 14 && $m === 0) return '14:00';

        return null;
    }

    /** Construye el mensaje de sector dinámico y avanza al paso sector. */
    private function buildSectorStep(BotSession $session): array
    {
        $this->pushHistory($session);
        $session->mergeEstado(['current_step' => 'sector', 'contador_invalidos' => 0]);
        return [$this->buildSectorMsg($session)];
    }

    /** Genera el texto del mensaje MSG_RES_04 con capacidad actualizada. */
    private function buildSectorMsg(BotSession $session): string
    {
        $datos    = $session->datos_parciales ?? [];
        $fecha    = $datos['fecha'] ?? '';
        $hora     = $datos['hora'] ?? null;
        $personas = RestaurantCapacity::extractPersonas($datos['numero_personas'] ?? '');

        $config   = \App\Models\RestaurantConfig::get();
        $snapshot = [];
        foreach (['salon', 'galeria', 'terraza', 'parrilla', 'patio'] as $s) {
            $usadas = RestaurantCapacity::personasEnSector($s, $fecha, $hora);
            $limite = $config->limiteParaSector($s);
            $snapshot[$s] = "{$usadas}/{$limite}";
        }
        $snapshot['total'] = RestaurantCapacity::personasEnRestaurante($fecha, $hora)
            . '/' . RestaurantCapacity::limiteTotalRestaurante($fecha);

        Log::info('[BOT][SECTOR_MSG] Generando selector de sector', [
            'numero'   => $session->numero_contacto,
            'fecha'    => $fecha,
            'hora'     => $hora,
            'personas' => $personas,
            'ocupacion'=> $snapshot,
        ]);

        return RestaurantCapacity::buildSectorMessage($fecha, $personas, $hora);
    }

    /**
     * Parsea formatos de fecha flexibles y devuelve Carbon si es válida y futura.
     * Acepta: 25/02/26, 25-02-26, 25/02, 25-02
     */
    private function parseEventDate(string $raw): ?Carbon
    {
        $text = trim(str_replace(['-', '.'], '/', $raw));

        // dd/mm/yyyy (año 4 dígitos)
        if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $text, $m)) {
            try {
                return Carbon::createFromFormat(
                    'd/m/Y',
                    str_pad($m[1], 2, '0', STR_PAD_LEFT) . '/' .
                    str_pad($m[2], 2, '0', STR_PAD_LEFT) . '/' .
                    $m[3]
                )->startOfDay();
            } catch (\Throwable) { return null; }
        }

        // dd/mm/yy
        if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{2})$/', $text, $m)) {
            try {
                return Carbon::createFromFormat(
                    'd/m/y',
                    str_pad($m[1], 2, '0', STR_PAD_LEFT) . '/' .
                    str_pad($m[2], 2, '0', STR_PAD_LEFT) . '/' .
                    $m[3]
                )->startOfDay();
            } catch (\Throwable) { return null; }
        }

        // dd/mm — infiere año siguiente solo en noviembre/diciembre
        if (preg_match('/^(\d{1,2})\/(\d{1,2})$/', $text, $m)) {
            try {
                $date = Carbon::createFromFormat('d/m/Y',
                    str_pad($m[1], 2, '0', STR_PAD_LEFT) . '/' .
                    str_pad($m[2], 2, '0', STR_PAD_LEFT) . '/' .
                    now()->year
                )->startOfDay();
                if ($date->lt(Carbon::today()) && now()->month >= 11) {
                    $date->addYear();
                }
                return $date;
            } catch (\Throwable) { return null; }
        }

        // "15 de julio" / "15 de julio de 2026"
        $lower = strtr(strtolower(trim($raw)), ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u']);
        $monthMap = [
            'enero'=>1,'febrero'=>2,'marzo'=>3,'abril'=>4,'mayo'=>5,'junio'=>6,
            'julio'=>7,'agosto'=>8,'septiembre'=>9,'octubre'=>10,'noviembre'=>11,'diciembre'=>12,
        ];
        $pattern = '/^(\d{1,2})\s+de\s+(' . implode('|', array_keys($monthMap)) . ')(?:\s+(?:de\s+)?(\d{4}))?$/';
        if (preg_match($pattern, $lower, $m)) {
            try {
                $day   = (int)$m[1];
                $month = $monthMap[$m[2]];
                $year  = isset($m[3]) && $m[3] ? (int)$m[3] : now()->year;
                $date  = Carbon::createFromDate($year, $month, $day)->startOfDay();
                if (!$date->isAfter(Carbon::today()) && !isset($m[3]) && now()->month >= 11) $date->addYear();
                return $date;
            } catch (\Throwable) { return null; }
        }

        return null;
    }

    /**
     * Parsea formatos de hora flexibles y devuelve 'HH:MM' o null.
     * Acepta: 20:00, 20.00, 20hs, 20h, 8pm, 8am, 20
     */
    private function parseEventTime(string $raw): ?string
    {
        $text = trim(strtolower($raw));

        // HH:MM, HH.MM, HH:MMhs, HH.MMhs (ej: 14:49, 14.49, 14:49hs, 14.49hs)
        if (preg_match('/^(\d{1,2})[:.](\d{2})\s*(?:h(?:s)?)?$/', $text, $m)) {
            $h = (int)$m[1]; $min = (int)$m[2];
            if ($h > 23 || $min > 59) return null;
            return sprintf('%02d:%02d', $h, $min);
        }

        // Nhs o Nh (ej: 20hs, 9h)
        if (preg_match('/^(\d{1,2})\s*h(?:s)?$/', $text, $m)) {
            $h = (int)$m[1];
            if ($h > 23) return null;
            return sprintf('%02d:00', $h);
        }

        // Npm o Nam (ej: 8pm, 10am)
        if (preg_match('/^(\d{1,2})\s*(am|pm)$/', $text, $m)) {
            $h = (int)$m[1];
            if ($m[2] === 'pm' && $h !== 12) $h += 12;
            if ($m[2] === 'am' && $h === 12) $h = 0;
            if ($h > 23) return null;
            return sprintf('%02d:00', $h);
        }

        // Número entero (ej: 20)
        if (preg_match('/^\d{1,2}$/', $text)) {
            $h = (int)$text;
            if ($h < 8 || $h > 23) return null;
            return sprintf('%02d:00', $h);
        }

        return null;
    }
}
