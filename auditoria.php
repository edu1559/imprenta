<?php
// Funciones compartidas para modificar pedidos y pagos de forma controlada:
// quién puede hacerlo, qué está bloqueado (caja cerrada, pedido cerrado)
// y el registro en la tabla 'modificaciones'.
// Requiere session_start() y una conexión mysqli ya abierta.

include_once(__DIR__ . '/sesion.php');

const ID_PERFIL_ADMINISTRADOR = 1;

// pedidos.estadoWeb (ver sql/2026-10-14_pedidos_web.sql). NULL = cargado por la imprenta.
const ESTADO_WEB_PENDIENTE = 1;
const ESTADO_WEB_APROBADO  = 2;
const ESTADO_WEB_RECHAZADO = 3;

function datosUsuarioActual($conn) {
    if (!usuarioLogueado()) return null;
    $id = (int)$_SESSION['idUsuario'];
    $stmt = $conn->prepare("SELECT idPerfil, puedeModificar FROM usuarios WHERE id = ?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc();
}

// Se lee de la base (no de la sesión) para que un cambio de permiso rija al instante.
function esAdministrador($conn) {
    $u = datosUsuarioActual($conn);
    return $u && (int)$u['idPerfil'] === ID_PERFIL_ADMINISTRADOR;
}

function puedeModificar($conn) {
    $u = datosUsuarioActual($conn);
    return $u && ((int)$u['idPerfil'] === ID_PERFIL_ADMINISTRADOR || (int)$u['puedeModificar'] === 1);
}

function registrarModificacion($conn, $entidad, $idEntidad, $idPedido, $accion, $valorAnterior, $valorNuevo, $motivo) {
    $idUsuario = (int)$_SESSION['idUsuario'];
    $stmt = $conn->prepare("INSERT INTO modificaciones
                              (fecha, idUsuario, entidad, idEntidad, idPedido, accion, valorAnterior, valorNuevo, motivo)
                            VALUES (NOW(), ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->bind_param('isiissss', $idUsuario, $entidad, $idEntidad, $idPedido, $accion, $valorAnterior, $valorNuevo, $motivo);
    return $stmt->execute();
}

// Terminado + entregado + pagado.
function pedidoCerrado($pedido) {
    return (int)$pedido['estadoProduccion'] === 3
        && (int)$pedido['estadoEntrega'] === 3
        && (int)$pedido['estadoPago'] === 3;
}

// Mantiene pedidos.fechaTerminado al día con estadoProduccion: se llama después de
// cada cambio de estado. La fecha es la de la primera vez que quedó terminado y se
// borra si el pedido vuelve a estar sin terminar.
function marcarFechaTerminado($conn, $idPedido) {
    $stmt = $conn->prepare("UPDATE pedidos
                            SET fechaTerminado = IF(estadoProduccion = 3, COALESCE(fechaTerminado, NOW()), NULL)
                            WHERE id = ?");
    $stmt->bind_param('i', $idPedido);
    return $stmt->execute();
}

// Un pago queda "en caja cerrada" si es anterior al último cierre de su medio.
function pagoEnCajaCerrada($conn, $idPago) {
    $stmt = $conn->prepare("SELECT p.fecha < cm.fechaUC AS cerrado
                            FROM pagos p
                            INNER JOIN cierreMedios cm ON cm.idMedio = p.idMedioPago
                            WHERE p.id = ?");
    $stmt->bind_param('i', $idPago);
    $stmt->execute();
    $fila = $stmt->get_result()->fetch_assoc();
    return $fila && (int)$fila['cerrado'] === 1;
}

function calcularEstadoPago($monto, $montoPagado) {
    if ($montoPagado <= 0.1) return 1;            // Sin pagar
    if ($monto - $montoPagado <= 0.1) return 3;   // Pagado
    return 2;                                     // Pago parcial
}

// Recalcula montoPagado y estadoPago del pedido a partir de sus pagos reales,
// que es lo que usan Finanzas y Cierre.
function recalcularPagosPedido($conn, $idPedido) {
    $stmt = $conn->prepare("SELECT p.monto, COALESCE(SUM(pg.monto), 0) AS pagado
                            FROM pedidos p
                            LEFT JOIN pagos pg ON pg.idPedido = p.id
                            WHERE p.id = ?
                            GROUP BY p.id");
    $stmt->bind_param('i', $idPedido);
    $stmt->execute();
    $fila = $stmt->get_result()->fetch_assoc();
    if (!$fila) return false;

    $pagado = (float)$fila['pagado'];
    $estado = calcularEstadoPago((float)$fila['monto'], $pagado);

    $upd = $conn->prepare("UPDATE pedidos SET montoPagado = ?, estadoPago = ? WHERE id = ?");
    $upd->bind_param('dii', $pagado, $estado, $idPedido);
    return $upd->execute();
}

// Una fecha cae en caja cerrada si es anterior al último cierre de ese medio.
function fechaEnCajaCerrada($conn, $fecha, $idMedio) {
    $stmt = $conn->prepare("SELECT ? < fechaUC AS cerrado FROM cierreMedios WHERE idMedio = ?");
    $stmt->bind_param('si', $fecha, $idMedio);
    $stmt->execute();
    $fila = $stmt->get_result()->fetch_assoc();
    return $fila && (int)$fila['cerrado'] === 1;
}

// Pago con los datos de su pedido y de su caja, para decidir si se puede tocar.
function cargarPago($conn, $idPago) {
    $stmt = $conn->prepare("SELECT pg.id, pg.fecha, pg.monto, pg.idMedioPago, pg.idPedido, pg.idCheque,
                                   mp.medio,
                                   p.estadoProduccion, p.estadoEntrega, p.estadoPago
                            FROM pagos pg
                            INNER JOIN pedidos p ON p.id = pg.idPedido
                            LEFT JOIN mediosPago mp ON mp.id = pg.idMedioPago
                            WHERE pg.id = ?");
    $stmt->bind_param('i', $idPago);
    $stmt->execute();
    $pago = $stmt->get_result()->fetch_assoc();
    if ($pago) {
        $pago['cajaCerrada'] = fechaEnCajaCerrada($conn, $pago['fecha'], (int)$pago['idMedioPago']);
    }
    return $pago;
}

// Motivo por el que un pago no se puede borrar ni modificar (null si se puede).
// En esos casos, la corrección se hace con un pago de ajuste.
function bloqueoPago($pago) {
    if (pedidoCerrado($pago)) return "El pedido está cerrado (terminado, entregado y pagado). Usá un pago de ajuste.";
    if ($pago['cajaCerrada'])  return "El pago ya está en una caja cerrada. Usá un pago de ajuste.";
    return null;
}

// Motivo por el que no se le puede cambiar el MEDIO a un pago (null si se puede). Es más
// permisivo que bloqueoPago: cambiar el medio no cambia cuánto se cobró, así que un
// administrador puede hacerlo aunque el pedido esté cerrado, mientras la caja siga abierta.
function bloqueoCambioMedio($pago, $esAdmin) {
    if ($pago['cajaCerrada']) return "El pago ya está en una caja cerrada. Usá un pago de ajuste.";
    if (pedidoCerrado($pago) && !$esAdmin) return "El pedido está cerrado: solo un administrador puede cambiarle el medio a un pago.";
    return null;
}

function describirPago($pago) {
    return '$' . number_format((float)$pago['monto'], 2, ',', '.') . ' en ' . ($pago['medio'] ?? $pago['idMedioPago'])
         . ' del ' . date('d/m/Y H:i', strtotime($pago['fecha']));
}

// Pedido con sus estados, si está anulado y cuántos pagos tiene.
function cargarPedido($conn, $idPedido) {
    $stmt = $conn->prepare("SELECT p.id, p.monto, p.montoPagado, p.anulado,
                                   p.estadoProduccion, p.estadoEntrega, p.estadoPago, p.estadoWeb,
                                   (SELECT COUNT(*) FROM pagos pg WHERE pg.idPedido = p.id) AS cantPagos
                            FROM pedidos p
                            WHERE p.id = ?");
    $stmt->bind_param('i', $idPedido);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc();
}

// Los textos de pedidos son latin1 (en MySQL, cp1252): un emoji u otro carácter de fuera
// hace fallar el INSERT ("Incorrect string value"). Se sacan antes de guardar.
function textoLatin1($texto) {
    return preg_replace('/[^\t\n\r\x{20}-\x{7E}\x{A0}-\x{FF}€‚ƒ„…†‡ˆ‰Š‹ŒŽ‘’“”•–—˜™š›œžŸ]/u', '', (string)$texto) ?? '';
}

// Pedido web que todavía nadie revisó: no se edita, cobra ni cierra hasta aprobarlo o rechazarlo.
function pedidoWebPendiente($pedido) {
    return (int)($pedido['estadoWeb'] ?? 0) === ESTADO_WEB_PENDIENTE;
}

function describirEstados($pedido) {
    return 'producción ' . $pedido['estadoProduccion'] . ', entrega ' . $pedido['estadoEntrega'] . ', pago ' . $pedido['estadoPago'];
}

// Movimientos entre medios de la caja abierta (posteriores al último cierre de cada medio),
// indexados por idMedio: ['cant' => n, 'neto' => +lo que entró −lo que salió].
function movimientosCajaAbierta($conn) {
    $res = mysqli_query($conn, "SELECT cm.idMedio, COUNT(m.id) AS cant,
                                       SUM(CASE WHEN m.idMedioDestino = cm.idMedio THEN m.monto ELSE -m.monto END) AS neto
                                FROM cierreMedios cm
                                INNER JOIN movimientosMedios m
                                        ON (m.idMedioOrigen = cm.idMedio OR m.idMedioDestino = cm.idMedio)
                                       AND m.fecha >= cm.fechaUC
                                GROUP BY cm.idMedio");
    $mov = [];
    while ($f = mysqli_fetch_assoc($res)) {
        $mov[$f['idMedio']] = ['cant' => (int)$f['cant'], 'neto' => (float)$f['neto']];
    }
    return $mov;
}

// Texto libre para guardar: sin espacios en los bordes, sin emojis (la conexión es utf8
// de 3 bytes) y cortado a $largo caracteres sin mbstring (no está en producción).
function textoCorto($texto, $largo) {
    $texto = trim(preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', (string)$texto) ?? '');
    preg_match('/^.{0,' . (int)$largo . '}/us', $texto, $m);
    return $m[0] ?? '';
}


// ---------------------------------------------------------------------------
// Registro de cambios: cómo se muestra cada fila de 'modificaciones'.
// Lo usan el Historial de un pedido y la página Administración → Registro de cambios.
// ---------------------------------------------------------------------------

const MOTIVO_YA_COBRADO = 'Cerrado desde Pedidos: ya estaba cobrado';
// Anulaciones hechas por los scripts de sql/limpieza/ (octubre 2026), no por una persona.
const MOTIVOS_ANULAR_LIMPIEZA = ['Presupuesto vencido', 'Tipo de pedido viejo', 'Pedido de tipo viejo (sistema anterior)'];

function pesosRegistro($n) {
    return ((float)$n < 0 ? '-$' : '$') . number_format(abs((float)$n), 0, ',', '.');
}

// Devuelve ['icono', 'texto', 'motivo', 'importante' (cambio hecho a mano), 'limpieza' (scripts)].
// $medios: [idMedio => nombre], para cierres y movimientos entre medios.
function describirModificacion($m, $medios = []) {
    $antes = $m['valorAnterior'];
    $despues = $m['valorNuevo'];
    $d = ['motivo' => $m['motivo'], 'importante' => true, 'limpieza' => false];
    switch ($m['entidad'] . '/' . $m['accion']) {
        case 'pedido/modificarMonto':
            $d += ['icono' => 'bi-pencil-square text-danger', 'texto' => 'Monto del pedido: ' . pesosRegistro($antes) . ' → ' . pesosRegistro($despues)];
            if ($m['motivo'] === 'Editar pedido') $d['motivo'] = null; // cambios anteriores al motivo obligatorio
            break;
        case 'pedido/anular':
            if (in_array($m['motivo'], MOTIVOS_ANULAR_LIMPIEZA, true)) $d = ['importante' => false, 'limpieza' => true] + $d;
            $d += ['icono' => 'bi-x-circle text-danger', 'texto' => 'Pedido anulado (monto ' . pesosRegistro(ltrim((string)$antes, '$')) . ')'];
            break;
        case 'pedido/reabrir':
            $d += ['icono' => 'bi-unlock text-warning', 'texto' => 'Pedido reabierto'];
            break;
        case 'pedido/aprobarWeb':
            $d = ['importante' => false] + $d;
            $d += ['icono' => 'bi-globe text-success', 'texto' => 'Pedido web aprobado por ' . pesosRegistro(ltrim((string)$despues, '$'))];
            break;
        case 'pedido/rechazarWeb':
            $d += ['icono' => 'bi-globe text-danger', 'texto' => 'Pedido web rechazado'];
            break;
        case 'pago/ajuste':
            $d += ['icono' => 'bi-wrench text-warning', 'texto' => "Pago de ajuste #{$m['idEntidad']}: " . (string)$despues];
            break;
        case 'pago/borrar':
            $d += ['icono' => 'bi-trash text-danger', 'texto' => 'Pago borrado: ' . $antes];
            break;
        case 'pago/cambiarMedio':
            $d += ['icono' => 'bi-arrow-left-right text-warning', 'texto' => "Pago #{$m['idEntidad']} movido de $antes a $despues"];
            break;
        case 'pago/modificarMonto':
            $d += ['icono' => 'bi-pencil-square text-danger', 'texto' => "Pago #{$m['idEntidad']}: monto " . pesosRegistro($antes) . ' → ' . pesosRegistro($despues)];
            break;
        case 'pedido/regularizar':
            // Botón "ya estaba cobrado" de Pedidos: lo hace un empleado y cierra el pedido sin que entre plata
            if ($m['motivo'] === MOTIVO_YA_COBRADO) {
                $saldo = json_decode((string)$despues, true)['pagoSinRegistro'] ?? 0;
                $d['motivo'] = null;
                $d += ['icono' => 'bi-lock text-danger',
                       'texto' => 'Cerrado como «ya estaba cobrado»' . ($saldo > 0 ? ': el saldo de ' . pesosRegistro($saldo) . ' quedó como pago sin registro' : '')];
                break;
            }
            // si no, es de los scripts de limpieza: sigue abajo
        case 'pago/regularizar':
            $d = ['importante' => false, 'limpieza' => true] + $d;
            $d += ['icono' => 'bi-gear text-secondary', 'texto' => 'Regularizado en la limpieza de datos'];
            break;
        case 'cierre/cierreParcial':
            $d = ['importante' => false, 'motivo' => null] + $d;
            $d += ['icono' => 'bi-lock text-secondary', 'texto' => 'Cierre parcial de ' . ($medios[$m['idEntidad']] ?? 'medio ' . $m['idEntidad']) . ': contado ' . pesosRegistro($despues)];
            break;
        case 'cierre/cierreTotal':
            $d = ['importante' => false, 'motivo' => null] + $d;
            $d += ['icono' => 'bi-check-all text-secondary', 'texto' => "Cierre total de caja #{$m['idEntidad']}"];
            break;
        case 'cierre/borrar':
            $d += ['icono' => 'bi-trash text-danger', 'texto' => "Cierre total #{$m['idEntidad']} borrado (era del " . date('d/m/Y H:i', strtotime((string)$antes)) . ')'];
            break;
        case 'movimiento/borrar':
            $mov = json_decode((string)$antes, true) ?: [];
            $d += ['icono' => 'bi-trash text-danger', 'texto' => 'Movimiento entre medios borrado: ' . pesosRegistro($mov['monto'] ?? 0)
                   . ' de ' . ($medios[$mov['idMedioOrigen'] ?? 0] ?? '?') . ' a ' . ($medios[$mov['idMedioDestino'] ?? 0] ?? '?')
                   . (!empty($mov['nota']) ? ' («' . $mov['nota'] . '»)' : '')];
            break;
        case 'pago/rechazoCheque':
            $d += ['icono' => 'bi-x-octagon text-danger', 'texto' => "Pago #{$m['idEntidad']} revertido: " . $despues];
            break;
        case 'cheque/entregar':
            $d = ['importante' => false] + $d;
            $d += ['icono' => 'bi-person-check text-success', 'texto' => "Cheque #{$m['idEntidad']} entregado " . $despues];
            break;
        case 'cheque/ingresar':
            $d = ['importante' => false] + $d;
            $d += ['icono' => 'bi-box-arrow-in-down text-primary', 'texto' => "Cheque #{$m['idEntidad']} ingresado: " . $despues];
            break;
        case 'cheque/canjear':
            $d = ['importante' => false] + $d;
            $d += ['icono' => 'bi-arrow-left-right text-success', 'texto' => "Cheque #{$m['idEntidad']} canjeado " . $despues];
            break;
        case 'cheque/depositar':
            $d = ['importante' => false] + $d;
            $d += ['icono' => 'bi-bank text-primary', 'texto' => "Cheque #{$m['idEntidad']} depositado " . $despues];
            break;
        case 'cheque/rechazar':
            $d += ['icono' => 'bi-x-octagon text-danger', 'texto' => "Cheque #{$m['idEntidad']} " . $despues];
            break;
        case 'cheque/volverCartera':
            $d += ['icono' => 'bi-arrow-counterclockwise text-warning', 'texto' => "Cheque #{$m['idEntidad']} volvió a cartera (estaba $antes)"];
            break;
        case 'dolar/cotizacion':
            $c = json_decode((string)$despues, true) ?: [];
            $fmt = fn($n) => '$' . number_format((float)$n, 2, ',', '.');
            $d = ['importante' => false] + $d;
            $d += ['icono' => 'bi-currency-dollar text-success',
                   'texto' => 'Cotización del dólar: ' . ($antes !== null ? $fmt($antes) . ' → ' : '') . $fmt($c['valor'] ?? 0)
                            . (!empty($c['compra']) && !empty($c['venta']) ? ' (compra ' . $fmt($c['compra']) . ' / venta ' . $fmt($c['venta']) . ')' : '')];
            break;
        case 'cheque/borrar':
            $d += ['icono' => 'bi-trash text-danger', 'texto' => "Cheque #{$m['idEntidad']} borrado: " . $antes];
            break;
        case 'cheque/editar':
            $d += ['icono' => 'bi-pencil-square text-warning', 'texto' => "Cheque #{$m['idEntidad']} corregido: " . $despues];
            break;
        case 'contacto/unir':
            $d += ['icono' => 'bi-intersect text-primary', 'texto' => 'Contactos unidos: ' . $despues];
            break;
        default:
            $d += ['icono' => 'bi-dot', 'texto' => $m['entidad'] . ' ' . $m['accion'] . ($antes !== null ? ": $antes" : '') . ($despues !== null ? " → $despues" : '')];
    }
    return $d;
}
