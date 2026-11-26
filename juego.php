<?php
session_start(); // Iniciamos la sesión al principio del archivo

// Nombre del jugador (si no hay sesión, mostramos "Invitado")
$usuario = $_SESSION['usuario'] ?? 'Invitado';

// ---------- ¿Quién es el jugador? ----------
// Con usuario logueado: su partida va atada a su nombre de usuario.
// Sin login (Invitado): le damos un código guardado en una cookie que dura 1 año.
if (isset($_SESSION['usuario'])) {
    $idJugador = 'u_' . sha1($_SESSION['usuario']);
} else {
    $codigo = $_COOKIE['isla_invitado'] ?? '';
    if (!preg_match('/^[a-f0-9]{32}$/', $codigo)) {
        $codigo = bin2hex(random_bytes(16));
        setcookie('isla_invitado', $codigo, [
            'expires'  => time() + 60 * 60 * 24 * 365,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    $idJugador = 'g_' . $codigo;
}

// ---------- Guardado en un archivo por jugador ----------
// La sesión de PHP se borra al cerrar el navegador o tras ~24 min sin uso,
// así que la partida se guarda en la carpeta "partidas/" junto a este archivo.
$carpetaPartidas = __DIR__ . '/partidas';
$archivoPartida  = $carpetaPartidas . '/' . $idJugador . '.json';

function prepararCarpeta($carpeta) {
    if (!is_dir($carpeta) && !@mkdir($carpeta, 0755, true)) return false;
    // Que nadie pueda descargar las partidas desde el navegador (servidores Apache)
    if (!file_exists($carpeta . '/.htaccess')) {
        @file_put_contents($carpeta . '/.htaccess', "Require all denied\nDeny from all\n");
    }
    return is_writable($carpeta);
}

function leerPartida($archivo) {
    if (!is_file($archivo)) return [];
    $datos = json_decode((string) @file_get_contents($archivo), true);
    return is_array($datos) ? $datos : [];
}

function escribirPartida($archivo, $carpeta, $datos) {
    if (!prepararCarpeta($carpeta)) {
        error_log("Juego: no se puede escribir en $carpeta (revisá los permisos de la carpeta)");
        return false;
    }
    return @file_put_contents($archivo, json_encode($datos), LOCK_EX) !== false;
}

$partida = leerPartida($archivoPartida);

// Semilla del mundo: si ya la calculás en otro lado (base de datos, login...), usá esa.
// Acá se genera a partir del jugador, así cada uno tiene siempre el mismo mundo.
if (!isset($partida['semilla'])) {
    $partida['semilla'] = crc32($idJugador) % 1000000;
    escribirPartida($archivoPartida, $carpetaPartidas, $partida);
}
$semilla = (int) $partida['semilla'];

// Hay dos "ranuras" dentro del archivo de la partida:
//   'estado' → autoguardado cada 5 s (para seguir donde estabas al volver a entrar)
//   'punto'  → punto de guardado de la tienda de campaña (a donde volvés si morís)
function limitarStat($valor) {
    return is_numeric($valor) ? max(0, min(100, (float) $valor)) : 100;
}
function limitarPos($valor) {
    return is_numeric($valor) ? max(-1000000, min(1000000, (float) $valor)) : 300;
}

// Revisa y limpia el estado que manda el navegador (nunca confiar en lo que llega por POST)
function leerEstado($json) {
    if (!is_string($json) || strlen($json) > 60000) return null;
    $e = json_decode($json, true);
    if (!is_array($e)) return null;

    $inventario = [];
    foreach (array_slice((array) ($e['inventario'] ?? []), 0, 12) as $slot) {
        if (is_array($slot) && isset($slot['id'], $slot['cantidad'])) {
            $inventario[] = [
                'id'       => preg_replace('/[^a-z_]/', '', (string) $slot['id']),
                'cantidad' => max(1, min(999, (int) $slot['cantidad'])),
            ];
        } else {
            $inventario[] = null;
        }
    }

    $colocados = [];
    foreach (array_slice((array) ($e['colocados'] ?? []), 0, 500) as $o) {
        if (is_array($o) && in_array($o['type'] ?? '', ['fogata', 'tienda'], true)) {
            $colocados[] = ['x' => limitarPos($o['x'] ?? 0), 'y' => limitarPos($o['y'] ?? 0), 'type' => $o['type']];
        }
    }

    // Zonas exploradas (para los objetivos de exploración)
    $zonas = [];
    foreach (array_slice((array) ($e['zonas'] ?? []), 0, 3000) as $z) {
        if (is_string($z) && preg_match('/^-?\d{1,6},-?\d{1,6}$/', $z)) $zonas[] = $z;
    }

    return [
        'nivel'      => max(1, min(1000, (int) ($e['nivel'] ?? 1))),
        'progreso'   => array_map('intval', array_slice((array) ($e['progreso'] ?? []), 0, 10)),
        'zonas'      => $zonas,
        'vida'       => limitarStat($e['vida'] ?? 100),
        'hambre'     => limitarStat($e['hambre'] ?? 100),
        'sed'        => limitarStat($e['sed'] ?? 100),
        'x'          => limitarPos($e['x'] ?? 300),
        'y'          => limitarPos($e['y'] ?? 300),
        'tiempo'     => is_numeric($e['tiempo'] ?? null) ? max(0, min(100000000, (float) $e['tiempo'])) : 20,
        'zombies'    => max(0, min(1000000, (int) ($e['zombies'] ?? 0))),
        'inventario' => $inventario,
        'colocados'  => $colocados,
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';
    $ok = false;
    if ($accion === 'guardar' || $accion === 'punto') {
        $estado = leerEstado($_POST['estado'] ?? null);
        if ($estado) {
            $partida[$accion === 'guardar' ? 'estado' : 'punto'] = $estado;
            $ok = escribirPartida($archivoPartida, $carpetaPartidas, $partida);
        }
    } elseif ($accion === 'borrar') {
        // "Empezar de cero": se borra el progreso (el mundo sigue siendo el mismo)
        unset($partida['estado'], $partida['punto']);
        $ok = escribirPartida($archivoPartida, $carpetaPartidas, $partida);
    }
    header('Content-Type: application/json');
    echo json_encode(['ok' => $ok]);
    exit;
}

$estadoGuardado = $partida['estado'] ?? null;
$puntoGuardado  = $partida['punto'] ?? null;
$puedeGuardar   = prepararCarpeta($carpetaPartidas);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <!-- Clave para que se adapte bien en celulares -->
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">
    <title>Tu Isla Privada</title>
    <style>
        * { box-sizing: border-box; }

        html, body {
            margin: 0;
            height: 100%;
        }

        body {
            display: flex;
            flex-direction: column;
            height: 100vh;
            height: 100dvh; /* alto real en móviles (descuenta la barra del navegador) */
            overflow: hidden;
            background: #0b3d5c;
            color: #fff;
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
            -webkit-user-select: none;
            user-select: none;
        }

        /* Texto que aparece si falta la imagen de un icono */
        .icono-texto {
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 0.55rem;
            font-weight: bold;
            line-height: 1;
            text-align: center;
            overflow: hidden;
        }

        /* ---------- Cabecera ---------- */
        header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 4px 16px;
            padding: 8px 16px;
        }
        h1 {
            display: flex;
            align-items: center;
            gap: 8px;
            margin: 0;
            font-size: clamp(1.1rem, 4vw, 1.6rem);
        }
        h1 .logo {
            width: 1.4em;
            height: 1.4em;
            object-fit: contain;
        }
        .hud {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 2px 6px;
            font-size: clamp(0.8rem, 2.8vw, 1rem);
            line-height: 1.4;
        }
        #reloj {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 2px 8px;
            border-radius: 999px;
            background: rgba(0, 0, 0, 0.3);
            font-weight: bold;
            font-variant-numeric: tabular-nums;
        }
        #reloj .icono-reloj {
            width: 18px;
            height: 18px;
            object-fit: contain;
        }
        #reloj.noche { background: rgba(40, 40, 110, 0.6); }

        /* Destello rojo al recibir un golpe */
        #flashDaño {
            position: absolute;
            inset: 0;
            border-radius: 8px;
            box-shadow: inset 0 0 70px 20px rgba(220, 0, 0, 0.85);
            opacity: 0;
            pointer-events: none;
        }

        /* Pantalla negra al dormir */
        #pantallaDormir {
            position: absolute;
            inset: 0;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 10px;
            border-radius: 8px;
            background: #000;
            font-size: 1.3rem;
            font-weight: bold;
            opacity: 0;
            pointer-events: none;
            transition: opacity 1s ease;
        }
        #pantallaDormir.visible { opacity: 1; }
        #pantallaDormir .item-icon { width: 64px; height: 64px; object-fit: contain; }

        /* ---------- Zona de juego ---------- */
        #stage {
            flex: 1;
            min-height: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 12px;
            padding: 8px;
        }
        /* En pantallas angostas (celular vertical) el crafteo pasa abajo del mapa */
        #stage.vertical { flex-direction: column; }

        #wrap {
            position: relative; /* para superponer la barra de stats y los controles */
            flex-shrink: 0;
        }
        canvas {
            display: block;
            width: 100%;
            height: 100%;
            border-radius: 8px;
            background-color: #7cb342; /* el pasto se dibuja dentro del canvas */
            touch-action: none;
        }

        /* ---------- Vida / Hambre / Sed ---------- */
        .stats {
            position: absolute;
            top: 8px;
            left: 8px;
            width: min(250px, 55%); /* nunca más ancho que la mitad del mapa */
            display: flex;
            flex-direction: column;
            gap: 6px;
            padding: 8px 10px;
            border-radius: 8px;
            background: rgba(0, 0, 0, 0.5);
            pointer-events: none;
        }
        .stat {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .stat .icon {
            width: 22px;
            height: 22px;
            object-fit: contain;
            flex-shrink: 0;
        }
        .stat .bar {
            flex: 1;
            min-width: 24px;
            height: 12px;
            border-radius: 6px;
            background: rgba(255, 255, 255, 0.2);
            overflow: hidden;
        }
        .stat .fill {
            height: 100%;
            width: 100%;
            border-radius: 6px;
            transition: width 0.2s linear;
        }
        .stat .num {
            min-width: 2.2em;
            text-align: right;
            font-weight: bold;
            font-variant-numeric: tabular-nums;
            font-size: 0.9rem;
        }
        #stat-vida   .fill { background: #e53935; }
        #stat-hambre .fill { background: #fb8c00; }
        #stat-sed    .fill { background: #1e88e5; }

        /* Parpadeo cuando un valor está bajo */
        .stat.low .num { color: #ff6b6b; }
        .stat.low .fill { animation: blink 0.8s infinite; }
        @keyframes blink { 50% { opacity: 0.35; } }

        /* ---------- Inventario (barra de objetos) ---------- */
        #inventario {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 4px;
            padding: 0 8px 6px;
        }
        #itemNombre {
            min-height: 1.2em;
            font-size: 0.85rem;
            font-weight: bold;
            text-shadow: 0 1px 2px #000;
        }
        #hotbar {
            display: flex;
            justify-content: center;
            gap: 6px;
        }
        .slot {
            position: relative;
            width: clamp(40px, 11vw, 56px);
            height: clamp(40px, 11vw, 56px);
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 0;
            border: 2px solid rgba(255, 255, 255, 0.25);
            border-radius: 8px;
            background: rgba(0, 0, 0, 0.45);
            color: #fff;
            cursor: pointer;
        }
        .slot.selected {
            border-color: #ffd54f;
            box-shadow: 0 0 0 2px rgba(255, 213, 79, 0.35);
        }
        .slot .item-icon {
            width: 72%;
            height: 72%;
            object-fit: contain;
            image-rendering: pixelated;
            pointer-events: none;
        }
        .slot .count {
            position: absolute;
            right: 3px;
            bottom: 1px;
            font-size: 0.75rem;
            font-weight: bold;
            text-shadow: 0 1px 2px #000;
        }
        .slot .key {
            position: absolute;
            left: 4px;
            top: 1px;
            font-size: 0.6rem;
            opacity: 0.55;
        }

        /* ---------- Panel lateral: nivel + crafteo ---------- */
        #panelLateral {
            display: flex;
            flex-direction: column;
            gap: 8px;
            flex-shrink: 0;
            min-height: 0;
        }

        /* ---------- Nivel y objetivos ---------- */
        #panelNivel {
            flex-shrink: 0;
            padding: 8px 10px;
            border: 1px solid rgba(255, 213, 79, 0.35);
            border-radius: 8px;
            background: rgba(0, 0, 0, 0.3);
        }
        .nivel-cabecera {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .nivel-cabecera .icono-nivel {
            width: 30px;
            height: 30px;
            object-fit: contain;
            flex-shrink: 0;
        }
        .nivel-cabecera strong {
            display: block;
            font-size: 1rem;
            color: #ffd54f;
        }
        #nivelTitulo { font-size: 0.78rem; opacity: 0.85; }
        .nivel-barra {
            height: 6px;
            margin: 6px 0;
            border-radius: 3px;
            background: rgba(255, 255, 255, 0.15);
            overflow: hidden;
        }
        .nivel-fill {
            height: 100%;
            width: 0;
            background: #ffd54f;
            transition: width 0.3s ease;
        }
        #listaObjetivos {
            display: flex;
            flex-direction: column;
            gap: 4px;
            margin: 0;
            padding: 0;
            list-style: none;
        }
        .objetivo {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 0.8rem;
        }
        .objetivo .item-icon {
            width: 18px;
            height: 18px;
            object-fit: contain;
            flex-shrink: 0;
        }
        .objetivo .texto { flex: 1; min-width: 0; }
        .objetivo .cuenta {
            font-variant-numeric: tabular-nums;
            font-weight: bold;
            opacity: 0.85;
        }
        /* Objetivo cumplido: verde, tachado y con una tilde dibujada con CSS */
        .objetivo.hecho { color: #a5d6a7; }
        .objetivo.hecho .texto { text-decoration: line-through; opacity: 0.8; }
        .objetivo.hecho .cuenta {
            width: 6px;
            height: 11px;
            margin: 0 4px 3px;
            border: solid #66bb6a;
            border-width: 0 2px 2px 0;
            transform: rotate(45deg);
            font-size: 0;
        }

        /* En celular vertical: todo el panel de nivel más compacto */
        #stage.vertical #panelLateral { overflow: hidden; }
        #stage.vertical #panelNivel { padding: 5px 8px; }
        #stage.vertical .nivel-cabecera .icono-nivel { width: 20px; height: 20px; }
        #stage.vertical .nivel-cabecera > div { display: flex; align-items: baseline; gap: 6px; }
        #stage.vertical .nivel-cabecera strong { display: inline; font-size: 0.85rem; }
        #stage.vertical .nivel-barra { height: 4px; margin: 4px 0; }
        #stage.vertical #listaObjetivos { gap: 1px; }
        #stage.vertical .objetivo { font-size: 0.72rem; }
        #stage.vertical .objetivo .item-icon { width: 14px; height: 14px; }
        #stage.vertical .objetivo .texto { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        #stage.vertical .panel-cabecera { padding: 5px 8px; }
        #stage.vertical .panel-cabecera h2 { font-size: 0.85rem; }
        #stage.vertical .panel-cabecera h2 .item-icon { width: 18px; height: 18px; }
        #stage.vertical #listaRecetas { padding: 6px; }

        /* Cartel de "¡Subiste de nivel!" */
        #nivelNuevo {
            position: absolute;
            left: 50%;
            top: 22%;
            display: none;
            flex-direction: column;
            align-items: center;
            gap: 4px;
            min-width: 60%;
            padding: 14px 20px;
            border: 2px solid #ffd54f;
            border-radius: 12px;
            background: rgba(20, 20, 10, 0.88);
            text-align: center;
            transform: translateX(-50%);
            pointer-events: none;
        }
        #nivelNuevo.visible {
            display: flex;
            animation: aparecerNivel 3.8s ease forwards;
        }
        #nivelNuevo .icono-nivel { width: 48px; height: 48px; object-fit: contain; }
        #nivelNuevo strong { font-size: 1.6rem; color: #ffd54f; }
        #nivelNuevo small { font-size: 0.85rem; color: #a5d6a7; }
        @keyframes aparecerNivel {
            0%   { opacity: 0; transform: translateX(-50%) scale(0.7); }
            10%  { opacity: 1; transform: translateX(-50%) scale(1.05); }
            15%  { transform: translateX(-50%) scale(1); }
            85%  { opacity: 1; }
            100% { opacity: 0; }
        }

        /* ---------- Panel de crafteo (siempre visible a la derecha) ---------- */
        #panelCrafteo {
            display: flex;
            flex-direction: column;
            flex: 1;
            min-height: 0;
            border: 1px solid rgba(255, 255, 255, 0.12);
            border-radius: 8px;
            background: rgba(0, 0, 0, 0.3);
            overflow: hidden;
        }
        .panel-cabecera {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            padding: 8px 10px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.12);
        }
        .panel-cabecera h2 {
            display: flex;
            align-items: center;
            gap: 8px;
            margin: 0;
            font-size: 1rem;
        }
        .panel-cabecera h2 .item-icon { width: 24px; height: 24px; object-fit: contain; }
        #disponibles {
            font-size: 0.75rem;
            color: #a5d6a7;
            white-space: nowrap;
        }
        #listaRecetas {
            flex: 1;
            min-height: 0;
            display: grid;
            grid-template-columns: 1fr;
            align-content: start;
            gap: 6px;
            padding: 8px;
            overflow-y: auto;
        }
        /* Abajo del mapa: las recetas en una fila que se desliza de costado */
        #stage.vertical #listaRecetas {
            grid-template-columns: none;
            grid-auto-flow: column;
            grid-auto-columns: minmax(210px, 1fr);
            overflow-x: auto;
            overflow-y: hidden;
        }
        .receta {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 6px;
            border: 1px solid rgba(255, 255, 255, 0.15);
            border-radius: 8px;
            background: rgba(255, 255, 255, 0.06);
        }
        .receta-img {
            position: relative;
            width: 44px;
            height: 44px;
            flex-shrink: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 8px;
            background: rgba(0, 0, 0, 0.35);
        }
        .receta-img .item-icon {
            width: 80%;
            height: 80%;
            object-fit: contain;
            image-rendering: pixelated;
        }
        .receta-img .candado {
            position: absolute;
            right: -4px;
            bottom: -4px;
            width: 24px;
            height: 24px;
            object-fit: contain;
            display: none;
            filter: drop-shadow(0 1px 2px #000);
        }
        .receta-info { flex: 1; min-width: 0; }
        .receta-info strong { display: block; font-size: 0.85rem; }
        .ingredientes {
            display: flex;
            flex-wrap: wrap;
            gap: 4px 10px;
            margin-top: 4px;
        }
        .ing {
            display: flex;
            align-items: center;
            gap: 3px;
            font-size: 0.8rem;
            font-variant-numeric: tabular-nums;
            color: #a5d6a7;
        }
        .ing .item-icon { width: 18px; height: 18px; object-fit: contain; }
        .ing.falta { color: #ef9a9a; }
        .requisito { display: block; margin-top: 3px; font-size: 0.72rem; color: #a5d6a7; }
        .requisito.falta { color: #ef9a9a; }
        .receta button {
            flex-shrink: 0;
            padding: 7px 9px;
            border: none;
            border-radius: 6px;
            background: #43a047;
            color: #fff;
            font-size: 0.8rem;
            font-weight: bold;
            cursor: pointer;
        }

        /* Receta bloqueada: en gris y con candado */
        .receta.bloqueada { opacity: 0.75; }
        .receta.bloqueada .receta-img .item-icon { filter: grayscale(1) brightness(0.6); }
        .receta.bloqueada .candado { display: block; }
        .receta.bloqueada button {
            background: rgba(255, 255, 255, 0.12);
            color: rgba(255, 255, 255, 0.45);
            cursor: not-allowed;
        }

        /* ---------- Controles táctiles (solo en pantallas táctiles) ---------- */
        .dpad {
            position: absolute;
            right: 12px;
            bottom: 12px;
            display: none;
            grid-template-columns: repeat(3, 52px);
            grid-template-rows: repeat(3, 52px);
            gap: 4px;
        }
        .dpad button, #btnAccion {
            border: none;
            background: rgba(0, 0, 0, 0.45);
            color: #fff;
            touch-action: none;
        }
        .dpad button {
            border-radius: 10px;
            font-size: 22px;
        }
        .dpad button:active, #btnAccion:active { background: rgba(0, 0, 0, 0.7); }
        .dpad [data-key="ArrowUp"]    { grid-column: 2; grid-row: 1; }
        .dpad [data-key="ArrowLeft"]  { grid-column: 1; grid-row: 2; }
        .dpad [data-key="ArrowRight"] { grid-column: 3; grid-row: 2; }
        .dpad [data-key="ArrowDown"]  { grid-column: 2; grid-row: 3; }

        #btnAccion {
            position: absolute;
            left: 12px;
            bottom: 12px;
            display: none;
            width: 76px;
            height: 76px;
            border-radius: 50%;
            font-size: 0.85rem;
            font-weight: bold;
        }
        #btnAccion.activo { background: rgba(251, 140, 0, 0.75); }

        @media (pointer: coarse) {
            .dpad { display: grid; }
            #btnAccion { display: block; }
            .hint-teclado, .slot .key { display: none; }
        }
        @media (pointer: fine) {
            .hint-tactil { display: none; }
        }

        /* Pantallas bajitas (celular acostado): todo más compacto para dejarle lugar al mapa */
        @media (max-height: 520px) {
            header { padding: 4px 12px; }
            h1 { font-size: 1rem; }
            .hud { font-size: 0.75rem; }
            footer, #itemNombre { display: none; }
            #inventario { padding-bottom: 4px; }
            .slot { width: 36px; height: 36px; }
            .stats { gap: 3px; padding: 5px 7px; }
            .stat .icon { width: 16px; height: 16px; }
            .stat .bar { height: 8px; }
            .stat .num { font-size: 0.7rem; }
            .dpad {
                right: 6px;
                bottom: 6px;
                grid-template-columns: repeat(3, 38px);
                grid-template-rows: repeat(3, 38px);
                gap: 2px;
            }
            .dpad button { font-size: 16px; }
            #btnAccion { left: 6px; bottom: 6px; width: 56px; height: 56px; font-size: 0.7rem; }
        }

        /* ---------- Game over ---------- */
        #gameOver {
            position: absolute;
            inset: 0;
            display: none;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 12px;
            border-radius: 8px;
            background: rgba(0, 0, 0, 0.7);
            text-align: center;
        }
        #gameOver.visible { display: flex; }
        #gameOver #btnReintentar { background: rgba(255, 255, 255, 0.18); }
        #gameOver h2 { margin: 0; font-size: clamp(1.4rem, 6vw, 2.2rem); }
        #gameOver button {
            padding: 10px 24px;
            border: none;
            border-radius: 8px;
            background: #fb8c00;
            color: #fff;
            font-size: 1rem;
            font-weight: bold;
            cursor: pointer;
        }

        footer {
            padding: 0 16px 8px;
            text-align: center;
            font-size: 0.8rem;
            opacity: 0.8;
        }
        footer p { margin: 0; }
    </style>
</head>
<body>

<header>
    <h1><img class="logo" src="img/logo.png" alt="" onerror="this.remove()"> Tu Isla Privada</h1>
    <div class="hud">
        <strong>Jugador:</strong> <?php echo htmlspecialchars($usuario); ?>
        &nbsp;·&nbsp;
        <strong>Nivel:</strong> <span id="hudNivel">1</span>
        &nbsp;·&nbsp;
        <strong>Posición:</strong> <span id="pos">0, 0</span>
        &nbsp;·&nbsp;
        <strong>Zona:</strong> <span id="zona">0, 0</span>
        &nbsp;·&nbsp;
        <span id="reloj"><span id="relojIcono"></span><span id="relojTexto">Día 1 · 08:00</span></span>
    </div>
</header>

<div id="stage">
    <div id="wrap">
        <canvas id="gameCanvas"></canvas>

        <!-- Indicadores: icono + barra + número -->
        <div class="stats">
            <div class="stat" id="stat-vida">
                <span class="icon" data-src="img/vida.png" data-alt="Vida"></span>
                <div class="bar"><div class="fill"></div></div>
                <span class="num">100</span>
            </div>
            <div class="stat" id="stat-hambre">
                <span class="icon" data-src="img/hambre.png" data-alt="Hambre"></span>
                <div class="bar"><div class="fill"></div></div>
                <span class="num">100</span>
            </div>
            <div class="stat" id="stat-sed">
                <span class="icon" data-src="img/sed.png" data-alt="Sed"></span>
                <div class="bar"><div class="fill"></div></div>
                <span class="num">100</span>
            </div>
        </div>

        <!-- Botón de acción y cruceta para celulares -->
        <button id="btnAccion">Acción</button>
        <div class="dpad">
            <button data-key="ArrowUp" aria-label="Arriba">▲</button>
            <button data-key="ArrowLeft" aria-label="Izquierda">◀</button>
            <button data-key="ArrowRight" aria-label="Derecha">▶</button>
            <button data-key="ArrowDown" aria-label="Abajo">▼</button>
        </div>

        <div id="flashDaño"></div>

        <div id="nivelNuevo">
            <span id="nivelNuevoIcono"></span>
            <strong id="nivelNuevoNumero">¡Nivel 2!</strong>
            <span id="nivelNuevoTitulo"></span>
            <small id="nivelNuevoRecompensa"></small>
        </div>

        <div id="pantallaDormir">
            <span id="dormirIcono"></span>
            <span>Durmiendo...</span>
        </div>

        <div id="gameOver">
            <h2>No sobreviviste</h2>
            <p id="tiempoSobrevivido"></p>
            <button id="btnCargar">Volver a mi tienda</button>
            <button id="btnReintentar">Empezar de cero</button>
        </div>
    </div>

    <!-- Panel lateral (a la derecha del mapa): nivel arriba, crafteo abajo -->
    <div id="panelLateral">
        <section id="panelNivel">
            <div class="nivel-cabecera">
                <span id="nivelIcono"></span>
                <div>
                    <strong id="nivelNumero">Nivel 1</strong>
                    <span id="nivelTitulo"></span>
                </div>
            </div>
            <div class="nivel-barra"><div class="nivel-fill"></div></div>
            <ul id="listaObjetivos"></ul>
        </section>

        <aside id="panelCrafteo">
            <div class="panel-cabecera">
                <h2 id="tituloCrafteo">Crafteo</h2>
                <span id="disponibles"></span>
            </div>
            <div id="listaRecetas"></div>
        </aside>
    </div>
</div>

<!-- Inventario -->
<div id="inventario">
    <div id="itemNombre"></div>
    <div id="hotbar"></div>
</div>

<footer>
    <p class="hint-teclado">WASD o flechas: moverte · E o Espacio: acción · 1-6: elegir objeto</p>
    <p class="hint-tactil">Cruceta: moverte · Botón redondo: acción · Tocá un casillero para elegir objeto</p>
</footer>

<script>
    const canvas = document.getElementById('gameCanvas');
    const ctx = canvas.getContext('2d');
    const stage = document.getElementById('stage');
    const wrap = document.getElementById('wrap');
    const seed = <?php echo json_encode($semilla); ?>;
    const esTactil = window.matchMedia('(pointer: coarse)').matches;

    // VIEW: cuántas unidades del mundo entran en la pantalla (la cámara sigue al jugador)
    // CHUNK: tamaño de cada zona del mapa que se genera sola al acercarte
    const VIEW = 600;
    const CHUNK = 600;

    // ================== PANTALLA ADAPTABLE ==================
    function resize() {
        const style = getComputedStyle(stage);
        const availW = stage.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
        const availH = stage.clientHeight - parseFloat(style.paddingTop) - parseFloat(style.paddingBottom);
        const GAP = 12;
        const PANEL_ALTO = 230; // alto del panel (nivel + crafteo) cuando va abajo del mapa
        const panelAncho = Math.max(220, Math.min(320, availW * 0.28));

        // Tamaño del mapa con el crafteo a la derecha y con el crafteo abajo
        const tamDerecha = Math.min(availW - panelAncho - GAP, availH);
        const tamAbajo = Math.min(availW, availH - PANEL_ALTO - GAP);

        // Preferimos a la derecha; solo va abajo si a la derecha el mapa quedaría demasiado chico
        const derecha = tamDerecha >= tamAbajo * 0.85;
        const size = Math.max(200, Math.floor(derecha ? tamDerecha : tamAbajo));

        stage.classList.toggle('vertical', !derecha);
        const panel = document.getElementById('panelLateral');
        panel.style.width = (derecha ? panelAncho : size) + 'px';
        panel.style.height = (derecha ? size : PANEL_ALTO) + 'px';

        wrap.style.width = size + 'px';
        wrap.style.height = size + 'px';

        // Resolución interna según la densidad de píxeles (nítido en pantallas retina)
        const dpr = window.devicePixelRatio || 1;
        canvas.width = Math.round(size * dpr);
        canvas.height = Math.round(size * dpr);
        escala = canvas.width / VIEW;
    }
    let escala = 1;
    window.addEventListener('resize', resize);
    window.addEventListener('orientationchange', resize);

    // ================== IMÁGENES ==================
    // Sprites del mapa (canvas)
    function cargarImagen(src, avisar = true) {
        const img = new Image();
        if (avisar) img.onerror = () => console.error(`No se pudo cargar la imagen: ${src}`);
        img.src = src;
        return img;
    }

    const images = {
        tree:   cargarImagen('img/arbol.png'),
        rock:   cargarImagen('img/roca.png'),
        player: cargarImagen('img/pj.png'),
        lago:   cargarImagen('img/lago.png'),
        conejo: cargarImagen('img/conejo.png'),
        jabali: cargarImagen('img/jabali.png'),
        fogata: cargarImagen('img/fogata.png'),
        tienda: cargarImagen('img/tienda.png'),
        zombie: cargarImagen('img/zombie.png'),
        pasto: cargarImagen('img/pasto.png', false) // textura del suelo (se repite como baldosas)
    };
    // Fondo anterior, solo se usa si no existe img/pasto.png
    const fondoWeb = cargarImagen('https://i.redd.it/icko709zs5c41.png', false);

    function isReady(img) {
        return img.complete && img.naturalWidth > 0;
    }

    // Iconos de la interfaz (HTML). Si una imagen falta, se muestra su nombre en texto.
    const imagenesFallidas = new Set();
    function crearIcono(src, alt, clase = 'item-icon') {
        const texto = () => {
            const span = document.createElement('span');
            span.className = clase + ' icono-texto';
            span.textContent = alt;
            return span;
        };
        if (imagenesFallidas.has(src)) return texto();

        const img = document.createElement('img');
        img.className = clase;
        img.alt = alt;
        img.src = src;
        img.draggable = false;
        img.onerror = () => {
            if (!imagenesFallidas.has(src)) console.error(`No se pudo cargar el icono: ${src}`);
            imagenesFallidas.add(src);
            img.replaceWith(texto());
        };
        return img;
    }

    // Iconos de vida, hambre y sed
    document.querySelectorAll('.stat .icon').forEach(span => {
        span.replaceWith(crearIcono(span.dataset.src, span.dataset.alt, 'icon'));
    });

    // Icono del título de crafteo y de la pantalla de dormir
    document.getElementById('tituloCrafteo').prepend(crearIcono('img/crafteo.png', ''));
    document.getElementById('dormirIcono').replaceWith(crearIcono('img/tienda.png', ''));

    // ================== OBJETOS DEL INVENTARIO ==================
    // Para agregar objetos nuevos, sumalos acá con su sprite en img/
    //   daño:  cuánto lastima a los animales     tala: poder contra árboles
    //   mina:  poder contra rocas                comida: cuánto hambre recupera
    //   colocable: se puede poner en el mapa
    const ITEMS = {
        hacha:        { nombre: 'Hacha',        img: 'img/hacha.png',        daño: 2, tala: 1, mina: 1 },
        pico:         { nombre: 'Pico',         img: 'img/pico.png',         daño: 1, mina: 2 },
        lanza:        { nombre: 'Lanza',        img: 'img/lanza.png',        daño: 4 },
        madera:       { nombre: 'Madera',       img: 'img/madera.png',       apilable: true, max: 50 },
        piedra:       { nombre: 'Piedra',       img: 'img/piedra.png',       apilable: true, max: 50 },
        piel:         { nombre: 'Piel',         img: 'img/piel.png',         apilable: true, max: 30 },
        carne:        { nombre: 'Carne cruda',  img: 'img/carne.png',        apilable: true, max: 20, comida: 15 },
        carne_cocida: { nombre: 'Carne cocida', img: 'img/carne_cocida.png', apilable: true, max: 20, comida: 40 },
        fogata:       { nombre: 'Fogata',       img: 'img/fogata.png',       apilable: true, max: 5, colocable: true },
        tienda:       { nombre: 'Tienda de campaña', img: 'img/tienda.png',  apilable: true, max: 3, colocable: true }
    };

    // ================== RECETAS DE CRAFTEO ==================
    // requiere: 'fogata' = hay que estar cerca de una fogata colocada en el mapa
    const RECETAS = [
        { id: 'pico',         cantidad: 1, ingredientes: { madera: 3, piedra: 3 } },
        { id: 'lanza',        cantidad: 1, ingredientes: { madera: 4, piedra: 2 } },
        { id: 'fogata',       cantidad: 1, ingredientes: { madera: 5, piedra: 4 } },
        { id: 'tienda',       cantidad: 1, ingredientes: { madera: 6, piel: 3 } },
        { id: 'carne_cocida', cantidad: 1, ingredientes: { carne: 1 }, requiere: 'fogata' }
    ];

    // ================== MUNDO INFINITO (CHUNKS) ==================
    // El mundo está dividido en zonas cuadradas de CHUNK x CHUNK.
    // Cada zona se genera la primera vez que te acercás y queda guardada en memoria,
    // así los árboles que talaste o las fogatas que pusiste siguen ahí si volvés.
    const INICIO = { x: 300, y: 300 };
    const player = {
        x: INICIO.x,
        y: INICIO.y,
        size: 32,
        speed: 180 // unidades por segundo
    };

    const chunks = new Map();
    let regenerando = []; // árboles y rocas que vuelven a aparecer después de un rato

    const HP_OBJETO = { tree: 3, rock: 4 };
    const REGENERACION = 60;     // segundos hasta que vuelve a crecer un árbol o aparecer una roca
    const OBJETOS_POR_CHUNK = 15;

    // Generador aleatorio con semilla (mulberry32): misma semilla = mismo mundo
    function makeRandom(s) {
        s = s >>> 0;
        return function () {
            s = (s + 0x6D2B79F5) >>> 0;
            let t = s;
            t = Math.imul(t ^ (t >>> 15), t | 1);
            t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
            return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
        };
    }

    // Semilla propia de cada zona: mezcla la semilla del mundo con las coordenadas de la zona
    function semillaChunk(cx, cy) {
        let h = (seed ^ Math.imul(cx, 0x27d4eb2d) ^ Math.imul(cy, 0x165667b1)) >>> 0;
        h = Math.imul(h ^ (h >>> 15), 0x85ebca6b);
        h = Math.imul(h ^ (h >>> 13), 0xc2b2ae35);
        return (h ^ (h >>> 16)) >>> 0;
    }

    function chunkDe(valor) {
        return Math.floor(valor / CHUNK);
    }

    // ¿El punto (x, y) está dentro del lago (agrandado en "margen")?
    function dentroDeLago(x, y, lago, margen = 0) {
        const dx = (x - lago.x) / (lago.rx + margen);
        const dy = (y - lago.y) / (lago.ry + margen);
        return dx * dx + dy * dy < 1;
    }

    function generarChunk(cx, cy) {
        const rand = makeRandom(semillaChunk(cx, cy));
        const x0 = cx * CHUNK;
        const y0 = cy * CHUNK;
        const esInicio = cx === chunkDe(INICIO.x) && cy === chunkDe(INICIO.y);
        const chunk = { cx, cy, lagos: [], objetos: [] };

        // --- Lagos (0 a 2 por zona, siempre enteros dentro de su zona) ---
        const numLagos = Math.floor(rand() * 3);
        for (let i = 0; i < numLagos; i++) {
            for (let intento = 0; intento < 30; intento++) {
                const rx = 40 + rand() * 45;
                const ry = 30 + rand() * 35;
                const x = x0 + rx + 20 + rand() * (CHUNK - 2 * rx - 40);
                const y = y0 + ry + 20 + rand() * (CHUNK - 2 * ry - 40);
                const radio = Math.max(rx, ry);

                const lejosDelInicio = !esInicio || Math.hypot(x - INICIO.x, y - INICIO.y) > radio + 60;
                const sinChocar = chunk.lagos.every(o =>
                    Math.hypot(x - o.x, y - o.y) > radio + Math.max(o.rx, o.ry) + 20);

                if (lejosDelInicio && sinChocar) {
                    chunk.lagos.push({ x, y, rx, ry });
                    break;
                }
            }
        }

        // --- Árboles y rocas (fuera de los lagos) ---
        for (let i = 0; i < OBJETOS_POR_CHUNK; i++) {
            for (let intento = 0; intento < 30; intento++) {
                const x = x0 + 15 + rand() * (CHUNK - 30);
                const y = y0 + 15 + rand() * (CHUNK - 30);
                const type = rand() > 0.5 ? 'tree' : 'rock';

                if (chunk.lagos.some(l => dentroDeLago(x, y, l, 20))) continue;
                if (esInicio && Math.hypot(x - INICIO.x, y - INICIO.y) < 50) continue;

                chunk.objetos.push({ x, y, type, hp: HP_OBJETO[type], shake: 0 });
                break;
            }
        }
        return chunk;
    }

    // Devuelve la zona (cx, cy); si todavía no existe, la genera
    function obtenerChunk(cx, cy) {
        const clave = cx + ',' + cy;
        let chunk = chunks.get(clave);
        if (!chunk) {
            chunk = generarChunk(cx, cy);
            chunks.set(clave, chunk);
        }
        return chunk;
    }

    // Las 9 zonas alrededor de un punto (la suya y las vecinas)
    function chunksAlrededor(x, y) {
        const cx = chunkDe(x);
        const cy = chunkDe(y);
        const lista = [];
        for (let dy = -1; dy <= 1; dy++) {
            for (let dx = -1; dx <= 1; dx++) lista.push(obtenerChunk(cx + dx, cy + dy));
        }
        return lista;
    }

    function objetosCerca(x, y) {
        return chunksAlrededor(x, y).flatMap(c => c.objetos);
    }

    function enLago(x, y, margen = 0) {
        // Basta con mirar la zona del punto y sus vecinas
        const cx = chunkDe(x);
        const cy = chunkDe(y);
        for (let dy = -1; dy <= 1; dy++) {
            for (let dx = -1; dx <= 1; dx++) {
                const chunk = chunks.get((cx + dx) + ',' + (cy + dy));
                if (chunk && chunk.lagos.some(l => dentroDeLago(x, y, l, margen))) return true;
            }
        }
        return false;
    }

    // Fogatas y tiendas que puso el jugador (se guardan en la partida)
    let colocados = [];

    function reiniciarMundo() {
        chunks.clear();     // vuelve todo a su estado original
        regenerando = [];
        colocados = [];
    }

    function updateRegeneracion(dt) {
        for (let i = regenerando.length - 1; i >= 0; i--) {
            const r = regenerando[i];
            r.t -= dt;
            // Espera a que el jugador no esté encima para reaparecer
            if (r.t <= 0 && Math.hypot(r.x - player.x, r.y - player.y) > 35) {
                r.chunk.objetos.push({ x: r.x, y: r.y, type: r.type, hp: HP_OBJETO[r.type], shake: 0 });
                regenerando.splice(i, 1);
            }
        }
    }

    // ================== ANIMALES ==================
    // Los sprites se dibujan mirando a la derecha y se espejan solos al ir a la izquierda.
    // Para agregar otro animal, sumalo acá y en MAX_ANIMALES.
    const ANIMALES = {
        conejo: {
            nombre: 'Conejo', img: images.conejo,
            size: 22, hp: 2, speed: 45, huida: 140, carne: 1, piel: 1,
            asustadizo: true   // huye apenas te acercás
        },
        jabali: {
            nombre: 'Jabalí', img: images.jabali,
            size: 32, hp: 5, speed: 30, huida: 85, carne: 3, piel: 2,
            asustadizo: false  // solo huye si lo golpeás
        }
    };
    const MAX_ANIMALES = { conejo: 5, jabali: 3 }; // cantidad que hay alrededor del jugador
    const RESPAWN_ANIMALES = 15;  // segundos para que aparezca uno nuevo después de cazar
    const DISTANCIA_DESPAWN = 1100; // los que quedan muy lejos desaparecen y aparecen otros cerca

    let animales = [];
    let timerRespawn = RESPAWN_ANIMALES;

    // Crea un animal a una distancia del jugador (por defecto fuera de la pantalla)
    function crearAnimal(tipo, distMin = 380, distMax = 650) {
        const def = ANIMALES[tipo];
        for (let intento = 0; intento < 50; intento++) {
            const ang = Math.random() * Math.PI * 2;
            const dist = distMin + Math.random() * (distMax - distMin);
            const x = player.x + Math.cos(ang) * dist;
            const y = player.y + Math.sin(ang) * dist;
            chunksAlrededor(x, y); // asegura que la zona exista para saber dónde hay lagos
            if (enLago(x, y, def.size)) continue;

            animales.push({
                tipo, x, y,
                hp: def.hp,
                dir: Math.random() * Math.PI * 2,
                quieto: false,
                tCambio: 0,
                huyendo: 0,
                shake: 0,
                mirandoIzq: false
            });
            return;
        }
    }

    function poblarAnimales() {
        animales = [];
        timerRespawn = RESPAWN_ANIMALES;
        for (const [tipo, max] of Object.entries(MAX_ANIMALES)) {
            for (let i = 0; i < max; i++) crearAnimal(tipo, 130, 500);
        }
    }

    function updateAnimales(dt) {
        for (let i = animales.length - 1; i >= 0; i--) {
            const a = animales[i];
            const def = ANIMALES[a.tipo];
            const half = def.size / 2;
            const dist = Math.hypot(a.x - player.x, a.y - player.y);

            // Quedó muy atrás: lo sacamos y aparece otro del mismo tipo cerca del jugador
            if (dist > DISTANCIA_DESPAWN) {
                animales.splice(i, 1);
                crearAnimal(a.tipo);
                continue;
            }

            if (a.shake > 0) a.shake -= dt;
            if (a.huyendo > 0) a.huyendo -= dt;
            a.tCambio -= dt;

            if (def.asustadizo && vivo && dist < 90) a.huyendo = Math.max(a.huyendo, 0.4);

            let vel;
            if (a.huyendo > 0) {
                // Corre en dirección contraria al jugador (con un poco de zigzag)
                a.dir = Math.atan2(a.y - player.y, a.x - player.x) + (Math.random() - 0.5) * 0.8;
                vel = def.huida;
            } else {
                // Paseo: cada tanto cambia de dirección o se queda quieto comiendo pasto
                if (a.tCambio <= 0) {
                    a.tCambio = 1 + Math.random() * 2.5;
                    a.quieto = Math.random() < 0.4;
                    a.dir = Math.random() * Math.PI * 2;
                }
                vel = a.quieto ? 0 : def.speed;
            }
            if (vel === 0) continue;

            const nx = a.x + Math.cos(a.dir) * vel * dt;
            const ny = a.y + Math.sin(a.dir) * vel * dt;

            if (enLago(nx, ny, half)) {
                a.dir += Math.PI; // choca con el agua: da la vuelta
                a.tCambio = 0.6;
            } else {
                a.x = nx;
                a.y = ny;
                if (Math.abs(Math.cos(a.dir)) > 0.1) a.mirandoIzq = Math.cos(a.dir) < 0;
            }
        }

        // Reaparecen de a poco los animales cazados
        timerRespawn -= dt;
        if (timerRespawn <= 0) {
            timerRespawn = RESPAWN_ANIMALES;
            for (const [tipo, max] of Object.entries(MAX_ANIMALES)) {
                if (animales.filter(a => a.tipo === tipo).length < max) crearAnimal(tipo);
            }
        }
    }

    // ================== DÍA Y NOCHE ==================
    // Un día completo dura CICLO segundos reales. El día 1 empieza a las 6:00.
    // Con 240 s: cada hora del juego dura 10 s; la noche (20:00 a 5:00) dura 1 min 30 s.
    const CICLO = 240;
    const TIEMPO_INICIAL = 20; // las 8:00 del día 1
    let tiempoMundo = TIEMPO_INICIAL;

    function horaDelDia() {
        const fraccion = (tiempoMundo % CICLO) / CICLO;
        return (fraccion * 24 + 6) % 24; // 0 a 24
    }

    function diaActual() {
        return Math.floor(tiempoMundo / CICLO) + 1; // el día cambia a las 6:00
    }

    function esDeNoche() {
        const h = horaDelDia();
        return h >= 20 || h < 5;
    }

    // Qué tan oscuro está (0 = pleno día, OSCURIDAD_MAX = noche cerrada)
    const OSCURIDAD_MAX = 0.85;
    function nivelOscuridad() {
        const h = horaDelDia();
        if (h >= 7 && h < 18) return 0;
        if (h >= 18 && h < 20) return OSCURIDAD_MAX * (h - 18) / 2;   // atardecer
        if (h >= 5 && h < 7)   return OSCURIDAD_MAX * (1 - (h - 5) / 2); // amanecer
        return OSCURIDAD_MAX;
    }

    // Reloj de la cabecera
    const iconoSol = crearIcono('img/sol.png', 'Día', 'icono-reloj');
    const iconoLuna = crearIcono('img/luna.png', 'Noche', 'icono-reloj');
    document.getElementById('relojIcono').replaceWith(iconoSol);
    let relojCache = '';
    function renderReloj() {
        const h = horaDelDia();
        const hh = String(Math.floor(h)).padStart(2, '0');
        const mm = String(Math.floor((h % 1) * 6) * 10).padStart(2, '0'); // de a 10 minutos
        const noche = esDeNoche();
        const texto = `Día ${diaActual()} · ${hh}:${mm}` + noche;
        if (texto === relojCache) return;
        relojCache = texto;

        document.getElementById('relojTexto').textContent = `Día ${diaActual()} · ${hh}:${mm}`;
        const reloj = document.getElementById('reloj');
        reloj.classList.toggle('noche', noche);
        const actual = reloj.firstElementChild;
        const correcto = noche ? iconoLuna : iconoSol;
        if (actual !== correcto) actual.replaceWith(correcto);
    }

    // ================== ZOMBIES ==================
    const ZOMBIE = {
        size: 30,
        hp: 6,
        speed: 55,      // más lentos que vos (180), podés escapar
        daño: 10,       // vida que te sacan por golpe
        cadencia: 1,    // segundos entre golpes
        vision: 450,    // a qué distancia te detectan
        miedoFuego: 85  // no se acercan a menos de esto de una fogata
    };
    const SPAWN_ZOMBIE = 4; // segundos entre apariciones durante la noche

    let zombies = [];
    let timerZombie = 0;
    let zombiesDerrotados = 0;
    let flashDaño = 0;

    // Cada noche salen más: 3 la primera, 4 la segunda... hasta 12
    function maxZombies() {
        return Math.min(12, 2 + diaActual());
    }

    function crearZombie() {
        for (let intento = 0; intento < 50; intento++) {
            const ang = Math.random() * Math.PI * 2;
            const dist = 380 + Math.random() * 250; // fuera de la pantalla
            const x = player.x + Math.cos(ang) * dist;
            const y = player.y + Math.sin(ang) * dist;
            chunksAlrededor(x, y);
            if (enLago(x, y, ZOMBIE.size)) continue;
            // No aparecen junto a una fogata
            if (objetosCerca(x, y).some(o => o.type === 'fogata' && Math.hypot(o.x - x, o.y - y) < ZOMBIE.miedoFuego * 2)) continue;

            zombies.push({
                x, y,
                hp: ZOMBIE.hp,
                dir: ang + Math.PI,
                tCambio: 0,
                cooldown: 0,
                shake: 0,
                mirandoIzq: false,
                quemandose: false
            });
            return;
        }
    }

    function moverConLagos(ent, dx, dy, margen) {
        const nx = ent.x + dx;
        const ny = ent.y + dy;
        let movio = false;
        if (!enLago(nx, ent.y, margen)) { ent.x = nx; movio = true; }
        if (!enLago(ent.x, ny, margen)) { ent.y = ny; movio = true; }
        return movio;
    }

    function updateZombies(dt) {
        const noche = esDeNoche();

        // Aparecen de noche
        if (noche) {
            timerZombie -= dt;
            if (timerZombie <= 0) {
                timerZombie = SPAWN_ZOMBIE;
                if (zombies.length < maxZombies()) crearZombie();
            }
        }

        for (let i = zombies.length - 1; i >= 0; i--) {
            const z = zombies[i];
            const dist = Math.hypot(z.x - player.x, z.y - player.y);
            if (z.cooldown > 0) z.cooldown -= dt;
            if (z.shake > 0) z.shake -= dt;

            // Se fueron muy lejos: desaparecen
            if (dist > 1100) { zombies.splice(i, 1); continue; }

            // De día se queman y desaparecen
            if (!noche) {
                z.quemandose = true;
                z.hp -= 1.5 * dt;
                if (z.hp <= 0) { zombies.splice(i, 1); continue; }
            }

            // ¿Hay una fogata cerca? Le tienen miedo al fuego
            const fogata = objetosCerca(z.x, z.y).find(o =>
                o.type === 'fogata' && Math.hypot(o.x - z.x, o.y - z.y) < ZOMBIE.miedoFuego);

            let vel = ZOMBIE.speed;
            if (fogata) {
                z.dir = Math.atan2(z.y - fogata.y, z.x - fogata.x); // se alejan del fuego
            } else if (dist < ZOMBIE.vision && vivo) {
                z.dir = Math.atan2(player.y - z.y, player.x - z.x); // te persiguen
            } else {
                // Deambulan
                z.tCambio -= dt;
                if (z.tCambio <= 0) {
                    z.tCambio = 2 + Math.random() * 2;
                    z.dir = Math.random() * Math.PI * 2;
                }
                vel = ZOMBIE.speed * 0.5;
            }

            // Se frenan al llegar a vos (no se te meten encima)
            const alcance = ZOMBIE.size / 2 + player.size / 2 - 4;
            if (dist > alcance || fogata) {
                moverConLagos(z, Math.cos(z.dir) * vel * dt, Math.sin(z.dir) * vel * dt, ZOMBIE.size * 0.3);
                if (Math.abs(Math.cos(z.dir)) > 0.1) z.mirandoIzq = Math.cos(z.dir) < 0;
            }

            // Ataque
            if (dist <= alcance + 6 && z.cooldown <= 0 && vivo && !durmiendo) {
                z.cooldown = ZOMBIE.cadencia;
                modificarStat('vida', -ZOMBIE.daño);
                flashDaño = 0.6;
                textoFlotante(`-${ZOMBIE.daño}`, '#ff5252');
                if (stats.vida.value <= 0) morir();
            }
        }
    }

    function zombieCercano() {
        let mejor = null;
        let distMin = Infinity;
        for (const z of zombies) {
            const d = Math.hypot(z.x - player.x, z.y - player.y);
            if (d < 28 + ZOMBIE.size / 2 && d < distMin) { distMin = d; mejor = z; }
        }
        return mejor;
    }

    // ================== DORMIR ==================
    let durmiendo = false;

    // Devuelve la tienda que tenés al lado (o null)
    function tiendaCercana() {
        return objetosCerca(player.x, player.y).find(o => o.type === 'tienda' &&
            Math.hypot(o.x - player.x, o.y - player.y) < 50) || null;
    }

    // Guarda la partida en la tienda: si morís, volvés acá con lo que tenías en este momento
    function guardarEnTienda(tienda) {
        const estado = obtenerEstado();
        // Reaparecés justo debajo de la tienda (o encima, si abajo hay agua)
        const abajo = { x: tienda.x, y: tienda.y + 30 };
        const arriba = { x: tienda.x, y: tienda.y - 34 };
        const lugar = enLago(abajo.x, abajo.y, player.size * 0.3) ? arriba : abajo;
        estado.x = lugar.x;
        estado.y = lugar.y;

        puntoGuardado = estado;
        enviarAlServidor('punto', estado);
        textoFlotante('Partida guardada', '#a5d6a7');
    }

    function dormir(tienda) {
        if (!esDeNoche()) {
            textoFlotante('Solo podés dormir de noche', '#ffe082');
            return;
        }
        if (zombies.some(z => Math.hypot(z.x - player.x, z.y - player.y) < 250)) {
            textoFlotante('¡Hay zombies cerca!', '#ff5252');
            return;
        }

        durmiendo = true;
        for (const k in keys) keys[k] = false;
        const pantalla = document.getElementById('pantallaDormir');
        pantalla.classList.add('visible');

        // Con la pantalla en negro: pasa la noche
        setTimeout(() => {
            tiempoMundo = (Math.floor(tiempoMundo / CICLO) + 1) * CICLO; // 6:00 del día siguiente
            zombies = [];
            modificarStat('vida', 30);    // descansar cura
            modificarStat('hambre', -20); // pero te levantás con hambre
            modificarStat('sed', -20);    // y con sed
            registrar('dormir');
            guardarEnTienda(tienda);      // dormir también guarda la partida
            guardarProgreso();
        }, 1100);

        setTimeout(() => {
            pantalla.classList.remove('visible');
            durmiendo = false;
            textoFlotante(`¡Buen día! Día ${diaActual()}`, '#ffe082');
        }, 2600);
    }

    // ================== NIVELES Y OBJETIVOS ==================
    // Cada nivel tiene objetivos; al cumplirlos todos subís de nivel y recibís la recompensa.
    //   evento:   se cuenta cada vez que pasa algo (desde que empezó el nivel)
    //   especial: 'dia' = llegar a ese día · 'zonas' = cantidad total de zonas exploradas
    // Para agregar niveles, sumalos acá. Después del último se generan niveles infinitos.
    const NIVELES = [
        {
            titulo: 'Primeros pasos',
            objetivos: [
                { evento: 'talar', cantidad: 3, texto: 'Talá árboles',         img: 'img/madera.png' },
                { evento: 'picar', cantidad: 2, texto: 'Picá rocas',           img: 'img/piedra.png' },
                { evento: 'beber', cantidad: 1, texto: 'Tomá agua de un lago', img: 'img/sed.png' }
            ],
            recompensa: { carne: 2 }
        },
        {
            titulo: 'Cazador',
            objetivos: [
                { evento: 'cazar',         cantidad: 3, texto: 'Cazá animales',   img: 'img/carne.png' },
                { evento: 'comer',         cantidad: 2, texto: 'Comé algo',       img: 'img/hambre.png' },
                { evento: 'craftear_pico', cantidad: 1, texto: 'Crafteá un pico', img: 'img/pico.png' }
            ],
            recompensa: { madera: 5, piedra: 3 }
        },
        {
            titulo: 'Campamento',
            objetivos: [
                { evento: 'colocar_fogata',        cantidad: 1, texto: 'Colocá una fogata', img: 'img/fogata.png' },
                { evento: 'craftear_carne_cocida', cantidad: 2, texto: 'Cociná carne',      img: 'img/carne_cocida.png' }
            ],
            recompensa: { piel: 2 }
        },
        {
            titulo: 'Refugio',
            objetivos: [
                { evento: 'colocar_tienda', cantidad: 1, texto: 'Armá una tienda de campaña', img: 'img/tienda.png' },
                { evento: 'dormir',         cantidad: 1, texto: 'Dormí una noche',            img: 'img/luna.png' }
            ],
            recompensa: { carne_cocida: 3 }
        },
        {
            titulo: 'Superviviente',
            objetivos: [
                { evento: 'zombie',         cantidad: 5, texto: 'Derrotá zombies',   img: 'img/zombie.png' },
                { especial: 'dia',          cantidad: 3, texto: 'Llegá al día 3',    img: 'img/sol.png' },
                { evento: 'craftear_lanza', cantidad: 1, texto: 'Crafteá una lanza', img: 'img/lanza.png' }
            ],
            recompensa: { carne_cocida: 5 }
        },
        {
            titulo: 'Explorador',
            objetivos: [
                { especial: 'zonas',      cantidad: 15, texto: 'Explorá zonas',   img: 'img/mapa.png' },
                { evento: 'cazar_jabali', cantidad: 3,  texto: 'Cazá jabalíes',   img: 'img/jabali.png' },
                { evento: 'talar',        cantidad: 15, texto: 'Talá árboles',    img: 'img/madera.png' }
            ],
            recompensa: { madera: 10, piedra: 10 }
        },
        {
            titulo: 'Leyenda de la isla',
            objetivos: [
                { evento: 'zombie', cantidad: 25, texto: 'Derrotá zombies', img: 'img/zombie.png' },
                { especial: 'dia',  cantidad: 7,  texto: 'Llegá al día 7',  img: 'img/sol.png' },
                { evento: 'picar',  cantidad: 30, texto: 'Picá rocas',      img: 'img/piedra.png' }
            ],
            recompensa: { carne_cocida: 10 }
        }
    ];

    // Niveles después del último: cada vez un poco más difíciles
    function datosNivel(n) {
        if (n <= NIVELES.length) return NIVELES[n - 1];
        const extra = n - NIVELES.length;
        const dia = 7 + extra * 2;
        return {
            titulo: `Leyenda ${extra + 1}`,
            objetivos: [
                { evento: 'zombie', cantidad: 20 + extra * 10, texto: 'Derrotá zombies', img: 'img/zombie.png' },
                { especial: 'dia',  cantidad: dia, texto: `Llegá al día ${dia}`, img: 'img/sol.png' },
                { especial: 'zonas', cantidad: 15 + extra * 10, texto: 'Explorá zonas', img: 'img/mapa.png' }
            ],
            recompensa: { carne_cocida: 5, lanza: 1 }
        };
    }

    let nivel = 1;
    let progresoNivel = [];          // progreso de cada objetivo del nivel actual
    const zonasVisitadas = new Set(); // zonas del mapa que ya pisaste
    let firmaNivel = null;

    function iniciarNivel(n, progreso = []) {
        nivel = n;
        progresoNivel = datosNivel(n).objetivos.map((_, i) => Number(progreso[i]) || 0);
        firmaNivel = null;
    }

    function progresoObjetivo(obj, i) {
        if (obj.especial === 'dia') return diaActual();
        if (obj.especial === 'zonas') return zonasVisitadas.size;
        return progresoNivel[i] || 0;
    }

    // Avisa que pasó algo (talar, cazar, craftear_pico...). Suma a los objetivos que lo piden.
    function registrar(evento, cantidad = 1) {
        datosNivel(nivel).objetivos.forEach((obj, i) => {
            if (obj.evento === evento) {
                progresoNivel[i] = Math.min(obj.cantidad, (progresoNivel[i] || 0) + cantidad);
            }
        });
        revisarNivel();
    }

    function revisarNivel() {
        if (!vivo) return;
        const datos = datosNivel(nivel);
        const completo = datos.objetivos.every((obj, i) => progresoObjetivo(obj, i) >= obj.cantidad);
        if (completo) subirNivel(datos);
    }

    function subirNivel(datos) {
        // Recompensa
        const recibido = [];
        for (const [id, cant] of Object.entries(datos.recompensa)) {
            const entro = cant - agregarItem(id, cant);
            if (entro > 0) recibido.push(`${entro} ${ITEMS[id].nombre.toLowerCase()}`);
        }

        iniciarNivel(nivel + 1);
        const siguiente = datosNivel(nivel);

        // Cartel
        document.getElementById('nivelNuevoNumero').textContent = `¡Nivel ${nivel}!`;
        document.getElementById('nivelNuevoTitulo').textContent = siguiente.titulo;
        document.getElementById('nivelNuevoRecompensa').textContent =
            recibido.length ? 'Recompensa: ' + recibido.join(', ') : 'Inventario lleno: no entró la recompensa';
        const cartel = document.getElementById('nivelNuevo');
        cartel.classList.remove('visible');
        void cartel.offsetWidth; // reinicia la animación
        cartel.classList.add('visible');

        guardarProgreso();
        revisarNivel(); // por si el próximo nivel ya está cumplido (por ejemplo, días o zonas)
    }

    // Iconos del panel y del cartel
    document.getElementById('nivelIcono').replaceWith(crearIcono('img/nivel.png', 'Nv', 'icono-nivel'));
    document.getElementById('nivelNuevoIcono').replaceWith(crearIcono('img/nivel.png', '', 'icono-nivel'));

    function renderNivel() {
        const datos = datosNivel(nivel);
        const progresos = datos.objetivos.map((obj, i) => Math.min(obj.cantidad, progresoObjetivo(obj, i)));
        const firma = nivel + ':' + progresos.join(',');
        if (firma === firmaNivel) return;
        firmaNivel = firma;

        document.getElementById('hudNivel').textContent = nivel;
        document.getElementById('nivelNumero').textContent = `Nivel ${nivel}`;
        document.getElementById('nivelTitulo').textContent = datos.titulo;

        // Barra: cuánto del nivel llevás completado
        const total = datos.objetivos.reduce((suma, obj, i) => suma + progresos[i] / obj.cantidad, 0);
        document.querySelector('#panelNivel .nivel-fill').style.width = (total / datos.objetivos.length * 100) + '%';

        const lista = document.getElementById('listaObjetivos');
        lista.innerHTML = '';
        datos.objetivos.forEach((obj, i) => {
            const li = document.createElement('li');
            li.className = 'objetivo' + (progresos[i] >= obj.cantidad ? ' hecho' : '');
            li.appendChild(crearIcono(obj.img, ''));
            const texto = document.createElement('span');
            texto.className = 'texto';
            texto.textContent = obj.texto;
            li.appendChild(texto);
            const cuenta = document.createElement('span');
            cuenta.className = 'cuenta';
            cuenta.textContent = obj.especial === 'dia' ? `día ${progresos[i]}` : `${progresos[i]}/${obj.cantidad}`;
            li.appendChild(cuenta);
            lista.appendChild(li);
        });
    }

    // ================== VIDA, HAMBRE Y SED ==================
    const stats = {
        vida:   { value: 100, max: 100 },
        hambre: { value: 100, max: 100 },
        sed:    { value: 100, max: 100 }
    };

    // ================== GUARDAR Y CARGAR LA PARTIDA ==================
    // Lo que viene guardado en la sesión de PHP
    const estadoGuardado = <?php echo json_encode($estadoGuardado); ?>;
    let puntoGuardado = <?php echo json_encode($puntoGuardado); ?>;

    // Todo lo que hace falta para retomar la partida
    function obtenerEstado() {
        return {
            vida:   stats.vida.value,
            hambre: stats.hambre.value,
            sed:    stats.sed.value,
            x:      player.x,
            y:      player.y,
            tiempo: tiempoMundo,
            zombies: zombiesDerrotados,
            nivel: nivel,
            progreso: progresoNivel,
            zonas: [...zonasVisitadas].slice(-3000),
            inventario: inventario.map(s => s && { id: s.id, cantidad: s.cantidad }),
            colocados:  colocados.map(o => ({ x: o.x, y: o.y, type: o.type }))
        };
    }

    // Pone el juego exactamente como estaba en ese estado
    function aplicarEstado(e) {
        stats.vida.value   = e.vida;
        stats.hambre.value = e.hambre;
        stats.sed.value    = e.sed;
        player.x = e.x;
        player.y = e.y;
        tiempoMundo = e.tiempo;
        zombiesDerrotados = e.zombies || 0;
        zombies = [];
        textos.length = 0;

        // Nivel, objetivos y zonas exploradas
        iniciarNivel(e.nivel || 1, e.progreso || []);
        zonasVisitadas.clear();
        (e.zonas || []).forEach(z => zonasVisitadas.add(z));

        // El mundo se vuelve a generar y le agregamos las fogatas y tiendas que habías puesto
        reiniciarMundo();
        for (const o of e.colocados || []) {
            const obj = { x: o.x, y: o.y, type: o.type, hp: 1, shake: 0 };
            obtenerChunk(chunkDe(o.x), chunkDe(o.y)).objetos.push(obj);
            colocados.push(obj);
        }

        // Inventario (ignorando objetos que ya no existan en ITEMS)
        inventario = new Array(INV_SIZE).fill(null);
        (e.inventario || []).slice(0, INV_SIZE).forEach((s, i) => {
            if (s && ITEMS[s.id]) inventario[i] = { id: s.id, cantidad: s.cantidad };
        });
        seleccionado = 0;
        renderInventario();

        chunksAlrededor(player.x, player.y);
        if (enLago(player.x, player.y, player.size * 0.3)) {
            player.x = INICIO.x;
            player.y = INICIO.y;
        }
        poblarAnimales();
    }

    // Partida nueva desde cero
    function estadoNuevo() {
        return {
            vida: 100, hambre: 100, sed: 100,
            x: INICIO.x, y: INICIO.y,
            tiempo: TIEMPO_INICIAL,
            zombies: 0,
            nivel: 1, progreso: [], zonas: [],
            inventario: [{ id: 'hacha', cantidad: 1 }], // ¡Arrancás con un hacha!
            colocados: []
        };
    }

    // Cartel rojo arriba si el servidor no puede guardar la partida
    function avisoGuardado(mostrar) {
        let aviso = document.getElementById('avisoGuardado');
        if (!mostrar) { if (aviso) aviso.remove(); return; }
        if (aviso) return;
        aviso = document.createElement('div');
        aviso.id = 'avisoGuardado';
        aviso.textContent = 'No se pudo guardar la partida: revisá que la carpeta "partidas" ' +
            'junto a juego.php exista y tenga permisos de escritura.';
        aviso.style.cssText = 'background:#c62828;color:#fff;padding:6px 12px;text-align:center;font-size:0.85rem;';
        document.body.prepend(aviso);
    }

    // alSalir = true cuando la página se está cerrando (ahí solo funciona sendBeacon)
    function enviarAlServidor(accion, estado, alSalir = false) {
        const datos = new FormData();
        datos.append('accion', accion);
        if (estado) datos.append('estado', JSON.stringify(estado));

        if (alSalir && navigator.sendBeacon) {
            navigator.sendBeacon(location.pathname, datos);
            return;
        }
        fetch(location.pathname, { method: 'POST', body: datos, keepalive: true, credentials: 'same-origin' })
            .then(r => r.json())
            .then(res => avisoGuardado(!res.ok))
            .catch(() => {}); // sin conexión: se reintenta en el próximo autoguardado
    }

    // Autoguardado (para seguir donde estabas al volver a entrar)
    function guardarProgreso(alSalir = false) {
        enviarAlServidor('guardar', obtenerEstado(), alSalir);
    }

    setInterval(() => { if (!durmiendo && vivo) guardarProgreso(); }, 5000); // cada 5 segundos
    window.addEventListener('pagehide', () => guardarProgreso(true)); // al cerrar o salir de la página
    document.addEventListener('visibilitychange', () => {
        // al cambiar de pestaña o minimizar en el celular
        if (document.visibilityState === 'hidden') guardarProgreso(true);
    });

    // Velocidades (por segundo). Ajustalas para balancear la dificultad.
    const RITMO = {
        hambre: 100 / 180,  // el hambre se vacía en 3 minutos
        sed:    100 / 120,  // la sed se vacía en 2 minutos
        daño:   5,          // vida perdida por segundo con hambre o sed en 0
        regen:  1           // vida recuperada por segundo si hambre y sed están por encima del 50%
    };

    let vivo = true;
    let tiempoVivo = 0;

    function updateStats(dt) {
        stats.hambre.value = Math.max(0, stats.hambre.value - RITMO.hambre * dt);
        stats.sed.value    = Math.max(0, stats.sed.value - RITMO.sed * dt);

        if (stats.hambre.value <= 0 || stats.sed.value <= 0) {
            stats.vida.value -= RITMO.daño * dt;
        } else if (stats.hambre.value > 50 && stats.sed.value > 50) {
            stats.vida.value += RITMO.regen * dt;
        }
        stats.vida.value = Math.max(0, Math.min(stats.vida.max, stats.vida.value));

        if (stats.vida.value <= 0) morir();
    }

    // Úsala cuando el jugador coma, beba o reciba daño, ej: modificarStat('hambre', +30)
    function modificarStat(nombre, cantidad) {
        const s = stats[nombre];
        s.value = Math.max(0, Math.min(s.max, s.value + cantidad));
    }

    // Actualiza las barras del HTML (solo si el número cambió)
    const hudCache = {};
    function renderStats() {
        for (const [nombre, s] of Object.entries(stats)) {
            const shown = Math.ceil(s.value);
            if (hudCache[nombre] === shown) continue;
            hudCache[nombre] = shown;

            const el = document.getElementById('stat-' + nombre);
            const pct = (s.value / s.max) * 100;
            el.querySelector('.fill').style.width = pct + '%';
            el.querySelector('.num').textContent = shown;
            el.classList.toggle('low', pct <= 25);
        }
    }

    // ================== INVENTARIO ==================
    const INV_SIZE = 6;
    let inventario = [];
    let seleccionado = 0;

    function resetInventario() {
        inventario = new Array(INV_SIZE).fill(null);
        seleccionado = 0;
        agregarItem('hacha', 1); // ¡Arrancás con un hacha!
    }

    // Agrega objetos; devuelve cuántos NO entraron (0 = entraron todos)
    function agregarItem(id, cantidad) {
        const def = ITEMS[id];
        let resto = cantidad;

        // Primero apila en casilleros que ya tienen ese objeto
        if (def.apilable) {
            for (const slot of inventario) {
                if (resto <= 0) break;
                if (slot && slot.id === id && slot.cantidad < def.max) {
                    const suma = Math.min(resto, def.max - slot.cantidad);
                    slot.cantidad += suma;
                    resto -= suma;
                }
            }
        }
        // Después usa casilleros vacíos
        for (let i = 0; i < INV_SIZE && resto > 0; i++) {
            if (inventario[i] === null) {
                const suma = def.apilable ? Math.min(resto, def.max) : 1;
                inventario[i] = { id, cantidad: suma };
                resto -= suma;
            }
        }
        renderInventario();
        return resto;
    }

    // Saca "cantidad" del objeto que está en el casillero "indice"
    function quitarItem(indice, cantidad = 1) {
        const slot = inventario[indice];
        if (!slot) return;
        slot.cantidad -= cantidad;
        if (slot.cantidad <= 0) inventario[indice] = null;
        renderInventario();
    }

    // Cuántas unidades de un objeto hay en total en el inventario
    function contarItem(id) {
        return inventario.reduce((total, s) => total + (s && s.id === id ? s.cantidad : 0), 0);
    }

    // Saca "cantidad" unidades de un objeto, buscándolo en cualquier casillero
    function quitarPorId(id, cantidad) {
        let resto = cantidad;
        for (let i = INV_SIZE - 1; i >= 0 && resto > 0; i--) {
            const s = inventario[i];
            if (s && s.id === id) {
                const saca = Math.min(resto, s.cantidad);
                s.cantidad -= saca;
                resto -= saca;
                if (s.cantidad <= 0) inventario[i] = null;
            }
        }
        renderInventario();
    }

    // La mejor herramienta que tengas en el inventario para algo ('tala', 'mina' o 'daño').
    // Se usa sola: no hace falta tenerla seleccionada.
    function mejorHerramienta(propiedad) {
        let mejor = 0;
        for (const s of inventario) {
            if (s && ITEMS[s.id][propiedad] > mejor) mejor = ITEMS[s.id][propiedad];
        }
        return mejor;
    }

    function itemSeleccionado() {
        const slot = inventario[seleccionado];
        return slot ? slot.id : null;
    }

    function seleccionar(i) {
        if (i < 0 || i >= INV_SIZE) return;
        seleccionado = i;
        renderInventario();
    }

    function renderInventario() {
        const hotbar = document.getElementById('hotbar');
        hotbar.innerHTML = '';

        inventario.forEach((slot, i) => {
            const btn = document.createElement('button');
            btn.className = 'slot' + (i === seleccionado ? ' selected' : '');
            btn.dataset.index = i;

            const key = document.createElement('span');
            key.className = 'key';
            key.textContent = i + 1;
            btn.appendChild(key);

            if (slot) {
                const def = ITEMS[slot.id];
                btn.title = def.nombre;
                btn.appendChild(crearIcono(def.img, def.nombre));
                if (slot.cantidad > 1) {
                    const count = document.createElement('span');
                    count.className = 'count';
                    count.textContent = slot.cantidad;
                    btn.appendChild(count);
                }
            }
            hotbar.appendChild(btn);
        });

        const sel = inventario[seleccionado];
        document.getElementById('itemNombre').textContent = sel ? ITEMS[sel.id].nombre : '';
        firmaCrafteo = null; // fuerza a redibujar el panel de crafteo
    }

    document.getElementById('hotbar').addEventListener('click', (e) => {
        const btn = e.target.closest('.slot');
        if (btn) seleccionar(Number(btn.dataset.index));
    });

    // ================== CRAFTEO ==================
    let firmaCrafteo = null; // para redibujar el panel solo cuando algo cambia

    function fogataCercana() {
        return objetosCerca(player.x, player.y).some(o => o.type === 'fogata' &&
            Math.hypot(o.x - player.x, o.y - player.y) < 70);
    }

    function requisitoCumplido(receta) {
        if (receta.requiere === 'fogata') return fogataCercana();
        return true;
    }

    function puedeCraftear(receta) {
        const materiales = Object.entries(receta.ingredientes)
            .every(([id, cant]) => contarItem(id) >= cant);
        return materiales && requisitoCumplido(receta);
    }

    function craftear(receta) {
        if (!vivo || !puedeCraftear(receta)) return;

        // Guardamos una copia por si el resultado no entra en el inventario
        const copia = inventario.map(s => s && { ...s });
        for (const [id, cant] of Object.entries(receta.ingredientes)) quitarPorId(id, cant);

        if (agregarItem(receta.id, receta.cantidad) > 0) {
            inventario = copia;
            renderInventario();
            textoFlotante('Inventario lleno', '#ef9a9a');
            return;
        }
        textoFlotante(`+${receta.cantidad} ${ITEMS[receta.id].nombre}`, '#a5d6a7');
        registrar('craftear_' + receta.id, receta.cantidad);
    }

    function renderCrafteo() {
        // Firma = estado actual de lo que muestra el panel; si no cambió, no redibujamos
        const disponibles = RECETAS.filter(puedeCraftear).length;
        const firma = RECETAS.map(r =>
            Object.keys(r.ingredientes).map(id => contarItem(id)).join(',') + ':' + requisitoCumplido(r)
        ).join('|');
        if (firma === firmaCrafteo) return;
        firmaCrafteo = firma;

        document.getElementById('disponibles').textContent =
            disponibles === 1 ? '1 disponible' : `${disponibles} disponibles`;

        const lista = document.getElementById('listaRecetas');
        lista.innerHTML = '';

        // Primero las que se pueden craftear
        const ordenadas = [...RECETAS].sort((a, b) => puedeCraftear(b) - puedeCraftear(a));

        for (const receta of ordenadas) {
            const item = ITEMS[receta.id];
            const puede = puedeCraftear(receta);

            const card = document.createElement('div');
            card.className = 'receta' + (puede ? '' : ' bloqueada');

            // Imagen del resultado + candado
            const caja = document.createElement('div');
            caja.className = 'receta-img';
            caja.appendChild(crearIcono(item.img, item.nombre));
            caja.appendChild(crearIcono('img/candado.png', 'Bloq.', 'candado'));
            card.appendChild(caja);

            // Nombre e ingredientes
            const info = document.createElement('div');
            info.className = 'receta-info';
            const titulo = document.createElement('strong');
            titulo.textContent = receta.cantidad > 1 ? `${item.nombre} x${receta.cantidad}` : item.nombre;
            info.appendChild(titulo);

            const ings = document.createElement('div');
            ings.className = 'ingredientes';
            for (const [id, cant] of Object.entries(receta.ingredientes)) {
                const tengo = contarItem(id);
                const ing = document.createElement('span');
                ing.className = 'ing' + (tengo >= cant ? '' : ' falta');
                ing.title = ITEMS[id].nombre;
                ing.appendChild(crearIcono(ITEMS[id].img, ITEMS[id].nombre));
                ing.appendChild(document.createTextNode(`${Math.min(tengo, cant)}/${cant}`));
                ings.appendChild(ing);
            }
            info.appendChild(ings);

            if (receta.requiere === 'fogata') {
                const req = document.createElement('small');
                req.className = 'requisito' + (fogataCercana() ? '' : ' falta');
                req.textContent = 'Requiere estar cerca de una fogata';
                info.appendChild(req);
            }
            card.appendChild(info);

            const btn = document.createElement('button');
            btn.textContent = 'Craftear';
            btn.disabled = !puede;
            btn.addEventListener('click', () => craftear(receta));
            card.appendChild(btn);

            lista.appendChild(card);
        }
    }

    // ================== ACCIONES ==================
    let cooldownAccion = 0;
    const textos = []; // textos flotantes ("+25 sed", "+3 madera"...)

    function textoFlotante(texto, color = '#fff') {
        textos.push({ texto, color, x: player.x, y: player.y - player.size / 2 - 6, t: 0 });
    }

    // Árbol o roca más cercano al jugador
    function objetoCercano() {
        let mejor = null;
        let distMin = 40;
        for (const o of objetosCerca(player.x, player.y)) {
            if (o.type !== 'tree' && o.type !== 'rock') continue;
            const d = Math.hypot(o.x - player.x, o.y - player.y);
            if (d < distMin) { distMin = d; mejor = o; }
        }
        return mejor;
    }

    function animalCercano() {
        let mejor = null;
        let distMin = Infinity;
        for (const a of animales) {
            const alcance = 28 + ANIMALES[a.tipo].size / 2;
            const d = Math.hypot(a.x - player.x, a.y - player.y);
            if (d < alcance && d < distMin) { distMin = d; mejor = a; }
        }
        return mejor;
    }

    function cercaDeLago() {
        return enLago(player.x, player.y, player.size / 2 + 14);
    }

    // Decide qué acción se puede hacer donde está el jugador (en orden de prioridad)
    function accionDisponible() {
        const zombie = zombieCercano();
        if (zombie) return { tipo: 'atacar', zombie };

        const animal = animalCercano();
        if (animal) return { tipo: 'cazar', animal };

        const sel = itemSeleccionado();
        const def = sel ? ITEMS[sel] : {};
        const obj = objetoCercano();

        if (obj && obj.type === 'tree' && mejorHerramienta('tala')) return { tipo: 'talar', obj };
        if (obj && obj.type === 'rock' && mejorHerramienta('mina')) return { tipo: 'picar', obj };
        const tienda = tiendaCercana();
        if (tienda) return { tipo: esDeNoche() ? 'dormir' : 'guardar', tienda };
        if (def.colocable) return { tipo: 'colocar' };
        if (def.comida) return { tipo: 'comer' };
        if (cercaDeLago()) return { tipo: 'beber' };
        if (obj) return { tipo: obj.type === 'tree' ? 'talar' : 'picar', obj };
        return null;
    }

    // Golpea un árbol o roca; al romperse da el recurso
    function golpearObjeto(obj, poder, recurso, cantidad) {
        obj.hp -= poder;
        obj.shake = 0.2;
        if (obj.hp > 0) {
            textoFlotante('¡Toc!');
            return;
        }
        const chunk = obtenerChunk(chunkDe(obj.x), chunkDe(obj.y));
        chunk.objetos.splice(chunk.objetos.indexOf(obj), 1);
        regenerando.push({ chunk, x: obj.x, y: obj.y, type: obj.type, t: REGENERACION });
        const recibido = cantidad - agregarItem(recurso, cantidad);
        textoFlotante(recibido > 0 ? `+${recibido} ${ITEMS[recurso].nombre.toLowerCase()}` : 'Inventario lleno', '#d7ccc8');
        registrar(obj.type === 'tree' ? 'talar' : 'picar');
    }

    function realizarAccion() {
        if (!vivo || durmiendo || cooldownAccion > 0) return;
        const accion = accionDisponible();
        if (!accion) return;
        cooldownAccion = 0.35;

        const sel = itemSeleccionado();

        if (accion.tipo === 'atacar') {
            const z = accion.zombie;
            const daño = Math.max(1, mejorHerramienta('daño'));
            z.hp -= daño;
            z.shake = 0.2;
            // Empujón hacia atrás
            const ang = Math.atan2(z.y - player.y, z.x - player.x);
            moverConLagos(z, Math.cos(ang) * 8, Math.sin(ang) * 8, ZOMBIE.size * 0.3);

            if (z.hp > 0) {
                textoFlotante(`-${daño}`, '#b9f6ca');
            } else {
                zombies.splice(zombies.indexOf(z), 1);
                zombiesDerrotados++;
                textoFlotante('Zombie derrotado', '#b9f6ca');
                registrar('zombie');
            }
        }

        if (accion.tipo === 'dormir') {
            dormir(accion.tienda);
        }

        if (accion.tipo === 'guardar') {
            guardarEnTienda(accion.tienda);
            guardarProgreso();
        }

        if (accion.tipo === 'cazar') {
            const a = accion.animal;
            const def = ANIMALES[a.tipo];
            const daño = Math.max(1, mejorHerramienta('daño')); // usa tu mejor arma; a mano pega 1
            a.hp -= daño;
            a.shake = 0.2;
            a.huyendo = 2; // golpeado, sale corriendo

            if (a.hp > 0) {
                textoFlotante(`-${daño}`, '#ff8a80');
            } else {
                animales.splice(animales.indexOf(a), 1);
                const recibido = def.carne - agregarItem('carne', def.carne);
                const pieles = def.piel - agregarItem('piel', def.piel);
                textoFlotante(recibido > 0 ? `+${recibido} carne, +${pieles} piel` : 'Inventario lleno', '#ffab91');
                registrar('cazar');
                registrar('cazar_' + a.tipo);
            }
        }

        if (accion.tipo === 'talar') {
            const tala = mejorHerramienta('tala');
            if (!tala) {
                textoFlotante('Necesitás un hacha', '#ffcc80');
                return;
            }
            golpearObjeto(accion.obj, tala, 'madera', 3);
        }

        if (accion.tipo === 'picar') {
            const mina = mejorHerramienta('mina');
            if (!mina) {
                textoFlotante('Necesitás un hacha o un pico', '#ffcc80');
                return;
            }
            golpearObjeto(accion.obj, mina, 'piedra', 2);
        }

        if (accion.tipo === 'colocar') {
            // Sirve para cualquier objeto colocable (fogata, tienda...)
            const x = player.x;
            const y = player.y + player.size / 2;
            const muyCerca = objetosCerca(x, y).some(o =>
                (o.type === 'fogata' || o.type === 'tienda') && Math.hypot(o.x - x, o.y - y) < 40);
            if (enLago(x, y, 15) || muyCerca) {
                textoFlotante('No se puede colocar acá', '#ef9a9a');
                return;
            }
            const nuevo = { x, y, type: sel, hp: 1, shake: 0 };
            obtenerChunk(chunkDe(x), chunkDe(y)).objetos.push(nuevo);
            colocados.push(nuevo);
            quitarItem(seleccionado, 1);
            textoFlotante(`${ITEMS[sel].nombre} colocada`, '#ffcc80');
            registrar('colocar_' + sel);
        }

        if (accion.tipo === 'comer') {
            const id = sel;
            if (stats.hambre.value >= stats.hambre.max) {
                textoFlotante('No tenés hambre');
                return;
            }
            quitarItem(seleccionado, 1);
            modificarStat('hambre', ITEMS[id].comida);
            textoFlotante(`+${ITEMS[id].comida} hambre`, '#ffcc80');
            registrar('comer');
        }

        if (accion.tipo === 'beber') {
            if (stats.sed.value >= stats.sed.max) {
                textoFlotante('No tenés sed');
                return;
            }
            modificarStat('sed', 25);
            textoFlotante('+25 sed', '#90caf9');
            registrar('beber');
        }
    }

    // ================== GAME OVER ==================
    function morir() {
        vivo = false;
        guardarProgreso();
        const min = Math.floor(tiempoVivo / 60);
        const seg = Math.floor(tiempoVivo % 60);
        document.getElementById('tiempoSobrevivido').textContent =
            `Llegaste al día ${diaActual()} · ${min} min ${seg} s · ${zombiesDerrotados} zombies derrotados`;

        // Si guardaste en una tienda, podés volver ahí
        const btnCargar = document.getElementById('btnCargar');
        btnCargar.style.display = puntoGuardado ? '' : 'none';
        if (puntoGuardado) {
            btnCargar.textContent = `Volver a mi tienda (día ${Math.floor(puntoGuardado.tiempo / CICLO) + 1})`;
        }
        document.getElementById('gameOver').classList.add('visible');
    }

    function revivir(estado, mensaje) {
        tiempoVivo = 0;
        aplicarEstado(estado);
        vivo = true;
        guardarProgreso();
        document.getElementById('gameOver').classList.remove('visible');
        if (mensaje) textoFlotante(mensaje, '#a5d6a7');
    }

    // Volver al último punto de guardado (la tienda)
    document.getElementById('btnCargar').addEventListener('click', () => {
        if (puntoGuardado) revivir(puntoGuardado, 'Volviste a tu tienda');
    });

    // Empezar de cero: se borra el punto de guardado
    document.getElementById('btnReintentar').addEventListener('click', () => {
        puntoGuardado = null;
        enviarAlServidor('borrar');
        revivir(estadoNuevo());
    });

    // ================== CONTROLES ==================
    // Se usa e.code (la tecla física), así WASD funciona aunque esté activado Bloq Mayús
    const keys = {};
    const TECLAS_MOVER = ['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'KeyW', 'KeyA', 'KeyS', 'KeyD'];

    window.addEventListener('keydown', (e) => {
        if (TECLAS_MOVER.includes(e.code)) {
            keys[e.code] = true;
            e.preventDefault(); // evita que la página haga scroll
        } else if (e.code === 'KeyE' || e.code === 'Space') {
            e.preventDefault();
            realizarAccion();
        } else if (/^Digit[1-9]$/.test(e.code)) {
            seleccionar(Number(e.code.slice(5)) - 1);
        }
    });
    window.addEventListener('keyup', (e) => {
        keys[e.code] = false;
        if (e.code === 'Space') e.preventDefault();
    });

    // Al tocar un botón (casillero, Craftear...) le quitamos el foco,
    // así después Espacio/E hacen la acción del juego y no "vuelven a apretar" ese botón
    document.addEventListener('click', (e) => {
        const btn = e.target.closest('button');
        if (btn) btn.blur();
    });

    // Cruceta táctil (usa los mismos nombres que las flechas del teclado)
    document.querySelectorAll('.dpad button').forEach(btn => {
        const key = btn.dataset.key;
        const press = (e) => { e.preventDefault(); keys[key] = true; };
        const release = (e) => { e.preventDefault(); keys[key] = false; };
        btn.addEventListener('pointerdown', press);
        btn.addEventListener('pointerup', release);
        btn.addEventListener('pointerleave', release);
        btn.addEventListener('pointercancel', release);
        btn.addEventListener('contextmenu', e => e.preventDefault());
    });

    // Botón de acción táctil
    const btnAccion = document.getElementById('btnAccion');
    btnAccion.addEventListener('pointerdown', (e) => {
        e.preventDefault();
        realizarAccion();
    });
    btnAccion.addEventListener('contextmenu', e => e.preventDefault());

    // Si la ventana pierde el foco, soltamos todas las teclas
    window.addEventListener('blur', () => {
        for (const k in keys) keys[k] = false;
    });

    // ================== LÓGICA ==================
    let timerNivel = 0;
    function update(dt) {
        if (cooldownAccion > 0) cooldownAccion -= dt;

        // Textos flotantes y sacudida de árboles/rocas
        for (let i = textos.length - 1; i >= 0; i--) {
            textos[i].t += dt;
            textos[i].y -= 25 * dt;
            if (textos[i].t > 1.2) textos.splice(i, 1);
        }
        objetosCerca(player.x, player.y).forEach(o => { if (o.shake > 0) o.shake -= dt; });
        if (flashDaño > 0) flashDaño = Math.max(0, flashDaño - dt * 1.5);

        if (!vivo || durmiendo) return;
        tiempoVivo += dt;
        tiempoMundo += dt;
        updateAnimales(dt);
        updateZombies(dt);
        updateRegeneracion(dt);

        let dx = 0, dy = 0;
        if (keys.ArrowUp    || keys.KeyW) dy -= 1;
        if (keys.ArrowDown  || keys.KeyS) dy += 1;
        if (keys.ArrowLeft  || keys.KeyA) dx -= 1;
        if (keys.ArrowRight || keys.KeyD) dx += 1;
        if (dx && dy) { dx *= Math.SQRT1_2; dy *= Math.SQRT1_2; } // misma velocidad en diagonal

        const step = player.speed * dt;

        // Sin bordes: el mapa sigue para siempre. Solo frenan los lagos.
        // Movemos cada eje por separado: así el jugador "resbala" por la orilla en vez de trabarse
        const nx = player.x + dx * step;
        if (!enLago(nx, player.y, player.size * 0.3)) player.x = nx;

        const ny = player.y + dy * step;
        if (!enLago(player.x, ny, player.size * 0.3)) player.y = ny;

        // Exploración: cada zona nueva que pisás cuenta para los objetivos
        const zona = chunkDe(player.x) + ',' + chunkDe(player.y);
        if (!zonasVisitadas.has(zona)) {
            zonasVisitadas.add(zona);
            revisarNivel();
        }

        // Objetivos que dependen del tiempo (llegar a un día): revisamos cada medio segundo
        timerNivel -= dt;
        if (timerNivel <= 0) {
            timerNivel = 0.5;
            revisarNivel();
        }

        updateStats(dt);
    }

    // ================== DIBUJO ==================
    // Suelo: la textura de pasto repetida en baldosas que se mueven con la cámara
    const BALDOSA = 300;
    function dibujarFondo(camX, camY) {
        const img = isReady(images.pasto) ? images.pasto : (isReady(fondoWeb) ? fondoWeb : null);
        if (!img) {
            ctx.fillStyle = '#7cb342';
            ctx.fillRect(camX, camY, VIEW, VIEW);
            return;
        }
        const inicioX = Math.floor(camX / BALDOSA) * BALDOSA;
        const inicioY = Math.floor(camY / BALDOSA) * BALDOSA;
        for (let x = inicioX; x < camX + VIEW; x += BALDOSA) {
            for (let y = inicioY; y < camY + VIEW; y += BALDOSA) {
                ctx.drawImage(img, x, y, BALDOSA + 1, BALDOSA + 1); // +1 evita rayitas entre baldosas
            }
        }
    }

    function dibujarLago(l) {
        ctx.save();
        ctx.beginPath();
        ctx.ellipse(l.x, l.y, l.rx, l.ry, 0, 0, Math.PI * 2);

        if (isReady(images.lago)) {
            // La imagen se recorta con forma de óvalo
            ctx.clip();
            ctx.drawImage(images.lago, l.x - l.rx, l.y - l.ry, l.rx * 2, l.ry * 2);
        } else {
            ctx.fillStyle = '#2f8fd0';
            ctx.fill();
        }
        ctx.restore();

        // Orilla de arena
        ctx.beginPath();
        ctx.ellipse(l.x, l.y, l.rx, l.ry, 0, 0, Math.PI * 2);
        ctx.strokeStyle = 'rgba(240, 220, 160, 0.9)';
        ctx.lineWidth = 3;
        ctx.stroke();
    }

    // Dibuja un sprite centrado; si la imagen falta, un marcador gris con su nombre
    function dibujarSprite(img, x, y, w, h, nombre) {
        if (isReady(img)) {
            ctx.drawImage(img, x - w / 2, y - h / 2, w, h);
        } else {
            ctx.fillStyle = 'rgba(0, 0, 0, 0.35)';
            ctx.fillRect(x - w / 2, y - h / 2, w, h);
            ctx.fillStyle = '#fff';
            ctx.font = 'bold 8px system-ui, sans-serif';
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillText(nombre, x, y);
            ctx.textBaseline = 'alphabetic';
        }
    }

    function dibujarObjeto(obj) {
        const offset = obj.shake > 0 ? Math.sin(obj.shake * 60) * 2 : 0;

        if (obj.type === 'fogata') {
            // Resplandor + leve parpadeo
            const t = performance.now() / 1000;
            const brillo = 0.25 + Math.sin(t * 8) * 0.05;
            const grad = ctx.createRadialGradient(obj.x, obj.y, 2, obj.x, obj.y, 45);
            grad.addColorStop(0, `rgba(255, 170, 60, ${brillo})`);
            grad.addColorStop(1, 'rgba(255, 170, 60, 0)');
            ctx.fillStyle = grad;
            ctx.beginPath();
            ctx.arc(obj.x, obj.y, 45, 0, Math.PI * 2);
            ctx.fill();
            const esc = 1 + Math.sin(t * 10) * 0.04;
            dibujarSprite(images.fogata, obj.x, obj.y, 28 * esc, 28 * esc, 'Fogata');
            return;
        }

        if (obj.type === 'tienda') {
            dibujarSprite(images.tienda, obj.x, obj.y - 6, 46, 46, 'Tienda');
            return;
        }

        const img = obj.type === 'tree' ? images.tree : images.rock;
        dibujarSprite(img, obj.x + offset, obj.y, 30, 30, obj.type === 'tree' ? 'Árbol' : 'Roca');
    }

    function dibujarAnimal(a) {
        const def = ANIMALES[a.tipo];
        const s = def.size;
        const offset = a.shake > 0 ? Math.sin(a.shake * 60) * 2 : 0;

        ctx.save();
        ctx.translate(a.x + offset, a.y);
        if (a.mirandoIzq) ctx.scale(-1, 1); // espejar el sprite
        if (a.shake > 0) ctx.filter = 'brightness(1.8)'; // destello al recibir un golpe
        dibujarSprite(def.img, 0, 0, s, s, isReady(def.img) ? '' : def.nombre);
        ctx.restore();

        // Barrita de vida si está herido
        if (a.hp < def.hp) {
            const w = s;
            ctx.fillStyle = 'rgba(0, 0, 0, 0.6)';
            ctx.fillRect(a.x - w / 2, a.y - s / 2 - 7, w, 4);
            ctx.fillStyle = '#e53935';
            ctx.fillRect(a.x - w / 2, a.y - s / 2 - 7, w * (a.hp / def.hp), 4);
        }
    }

    function dibujarZombie(z) {
        const s = ZOMBIE.size;
        const offset = z.shake > 0 ? Math.sin(z.shake * 60) * 2 : 0;

        ctx.save();
        ctx.translate(z.x + offset, z.y);
        if (z.mirandoIzq) ctx.scale(-1, 1);
        if (z.shake > 0) ctx.filter = 'brightness(1.8)';
        else if (z.quemandose) ctx.filter = 'sepia(1) saturate(4) hue-rotate(-20deg)'; // se queman al amanecer
        dibujarSprite(images.zombie, 0, 0, s, s, 'Zombie');
        ctx.restore();

        if (z.hp < ZOMBIE.hp) {
            ctx.fillStyle = 'rgba(0, 0, 0, 0.6)';
            ctx.fillRect(z.x - s / 2, z.y - s / 2 - 7, s, 4);
            ctx.fillStyle = '#76ff03';
            ctx.fillRect(z.x - s / 2, z.y - s / 2 - 7, s * Math.max(0, z.hp / ZOMBIE.hp), 4);
        }
    }

    // Oscuridad de la noche con "agujeros" de luz alrededor del jugador y de las fogatas
    const capaOscura = document.createElement('canvas');
    const ctxOscuro = capaOscura.getContext('2d');

    function dibujarOscuridad(camX, camY) {
        const nivel = nivelOscuridad();
        if (nivel <= 0) return;

        if (capaOscura.width !== canvas.width || capaOscura.height !== canvas.height) {
            capaOscura.width = canvas.width;
            capaOscura.height = canvas.height;
        }
        const W = capaOscura.width;
        ctxOscuro.globalCompositeOperation = 'source-over';
        ctxOscuro.clearRect(0, 0, W, W);
        ctxOscuro.fillStyle = `rgba(5, 10, 35, ${nivel})`;
        ctxOscuro.fillRect(0, 0, W, W);

        // Borramos la oscuridad donde hay luz
        ctxOscuro.globalCompositeOperation = 'destination-out';
        const luz = (wx, wy, radio, fuerza) => {
            const sx = (wx - camX) * escala;
            const sy = (wy - camY) * escala;
            const r = radio * escala;
            const g = ctxOscuro.createRadialGradient(sx, sy, r * 0.2, sx, sy, r);
            g.addColorStop(0, `rgba(0, 0, 0, ${fuerza})`);
            g.addColorStop(1, 'rgba(0, 0, 0, 0)');
            ctxOscuro.fillStyle = g;
            ctxOscuro.beginPath();
            ctxOscuro.arc(sx, sy, r, 0, Math.PI * 2);
            ctxOscuro.fill();
        };

        luz(player.x, player.y, 110, 0.9); // lo que ves alrededor tuyo
        const t = performance.now() / 1000;
        for (const o of objetosCerca(player.x, player.y)) {
            if (o.type === 'fogata') luz(o.x, o.y, 170 + Math.sin(t * 9) * 6, 1);
        }

        // Pegamos la capa sobre la pantalla (sin la transformación de la cámara)
        ctx.save();
        ctx.setTransform(1, 0, 0, 1, 0, 0);
        ctx.drawImage(capaOscura, 0, 0);
        ctx.restore();
    }

    function dibujarJugador() {
        const half = player.size / 2;
        if (isReady(images.player)) {
            ctx.drawImage(images.player, player.x - half, player.y - half, player.size, player.size);
        } else {
            ctx.fillStyle = 'blue';
            ctx.fillRect(player.x - half, player.y - half, player.size, player.size);
        }
    }

    function dibujarTexto(texto, x, y, color, alpha = 1) {
        ctx.save();
        ctx.globalAlpha = alpha;
        ctx.font = 'bold 13px system-ui, sans-serif';
        ctx.textAlign = 'center';
        ctx.lineWidth = 3;
        ctx.strokeStyle = 'rgba(0, 0, 0, 0.8)';
        ctx.strokeText(texto, x, y);
        ctx.fillStyle = color;
        ctx.fillText(texto, x, y);
        ctx.restore();
    }

    const NOMBRE_ACCION = {
        atacar: 'Atacar', dormir: 'Dormir', guardar: 'Guardar',
        cazar: 'Cazar', talar: 'Talar', picar: 'Picar',
        colocar: 'Colocar', comer: 'Comer', beber: 'Beber'
    };

    let ultimaEtiqueta = null;
    function actualizarBotonAccion(accion) {
        const etiqueta = accion ? NOMBRE_ACCION[accion.tipo] : 'Acción';
        if (etiqueta === ultimaEtiqueta) return;
        ultimaEtiqueta = etiqueta;
        btnAccion.textContent = etiqueta;
        btnAccion.classList.toggle('activo', !!accion);
    }

    function draw() {
        // Cámara: el jugador siempre queda en el centro de la pantalla
        const camX = Math.round((player.x - VIEW / 2) * escala) / escala;
        const camY = Math.round((player.y - VIEW / 2) * escala) / escala;

        ctx.setTransform(escala, 0, 0, escala, -camX * escala, -camY * escala);
        ctx.imageSmoothingEnabled = false; // sprites pixel-art nítidos; quitalo si preferís suavizado

        // A partir de acá todo se dibuja en coordenadas del mundo
        dibujarFondo(camX, camY);

        const visibles = chunksAlrededor(player.x, player.y);
        visibles.forEach(c => c.lagos.forEach(dibujarLago));

        // Lo que está "más arriba" se dibuja primero, así el jugador y los animales pueden pasar detrás de un árbol
        const dibujables = [
            ...visibles.flatMap(c => c.objetos).map(o => ({ y: o.y, fn: () => dibujarObjeto(o) })),
            ...animales.map(a => ({ y: a.y, fn: () => dibujarAnimal(a) })),
            ...zombies.map(z => ({ y: z.y, fn: () => dibujarZombie(z) })),
            { y: player.y, fn: dibujarJugador }
        ];
        dibujables.sort((a, b) => a.y - b.y).forEach(d => d.fn());

        // La oscuridad va encima del mundo, pero debajo de los textos
        dibujarOscuridad(camX, camY);

        // Indicador de acción disponible
        const accion = vivo && !durmiendo ? accionDisponible() : null;
        if (accion && !esTactil) {
            dibujarTexto(`[E] ${NOMBRE_ACCION[accion.tipo]}`, player.x, player.y + player.size / 2 + 16, '#ffe082');
        }
        actualizarBotonAccion(accion);

        textos.forEach(t => dibujarTexto(t.texto, t.x, t.y, t.color, 1 - t.t / 1.2));

        document.getElementById('flashDaño').style.opacity = flashDaño;
        renderReloj();
        renderNivel();

        document.getElementById('pos').textContent = `${Math.round(player.x)}, ${Math.round(player.y)}`;
        document.getElementById('zona').textContent = `${chunkDe(player.x)}, ${chunkDe(player.y)}`;
        renderStats();
        renderCrafteo();
    }

    // ================== BUCLE PRINCIPAL ==================
    // Si algo falla, mostramos el error arriba en lugar de que el juego quede congelado
    let errorMostrado = false;
    function mostrarError(err) {
        console.error(err);
        if (errorMostrado) return;
        errorMostrado = true;
        const lugar = (err && err.stack ? err.stack.split('\n').slice(0, 2).join(' ') : '');
        const aviso = document.createElement('div');
        aviso.style.cssText = 'background:#b71c1c;color:#fff;padding:6px 12px;font-size:0.8rem;' +
            'font-family:monospace;white-space:pre-wrap;word-break:break-word;';
        aviso.textContent = 'Error en el juego (copialo para arreglarlo): ' + (err && err.message ? err.message : err) +
            (lugar ? '\n' + lugar : '');
        document.body.prepend(aviso);
    }
    window.addEventListener('error', (e) => mostrarError(e.error || e.message));

    let lastTime = performance.now();
    function gameLoop(now) {
        const dt = Math.min((now - lastTime) / 1000, 0.1); // segundos desde el último frame
        lastTime = now;
        try {
            update(dt);
            draw();
        } catch (err) {
            mostrarError(err); // el juego sigue corriendo aunque haya un error
        }
        requestAnimationFrame(gameLoop);
    }

    // Al abrir la página:
    //  - si hay autoguardado y estabas vivo → seguís donde estabas
    //  - si habías muerto y tenés tienda   → volvés a tu tienda
    //  - si no                             → partida nueva
    if (estadoGuardado && estadoGuardado.vida > 0) {
        aplicarEstado(estadoGuardado);
    } else if (puntoGuardado) {
        aplicarEstado(puntoGuardado);
        textoFlotante('Volviste a tu tienda', '#a5d6a7');
    } else {
        aplicarEstado(estadoNuevo());
    }
    if (!<?php echo json_encode($puedeGuardar); ?>) avisoGuardado(true);
    resize(); // después de dibujar el inventario, para que el mapa ocupe el espacio que queda
    requestAnimationFrame(gameLoop);
</script>
</body>
</html>