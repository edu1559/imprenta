<?php
// Contactos → Unir contactos (unirContactos.php): une un contacto repetido ("se une") al que
// queda. Todo lo que apunta al que se une pasa al que queda (pedidos, cheques, tercerizados,
// papeles, insumos), los datos vacíos del que queda se completan con los del otro y las notas
// se juntan. El que se une se guarda entero en contactosFusionados (con idNuevo) y se borra;
// queda en el registro de cambios (entidad 'contacto', acción 'unir'). Solo administradores.
//   opcion=vista: tabla con los datos de los dos, el resultado y lo que se pasa
//   opcion=unir:  hace la unión
include_once(__DIR__ . '/../sesion.php');
include_once(__DIR__ . '/../conexion.php');
include_once(__DIR__ . '/../auditoria.php');
exigirPermisoAjax('contactos/unirContactos.php');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);   // un error a mitad de la unión la revierte entera
$conn = conectar();
if (!esAdministrador($conn)) {
    echo "❌ Solo un administrador puede unir contactos.";
    exit;
}

// Lo que apunta a un contacto: tabla, columna y cómo se muestra
const REFERENCIAS_CONTACTO = [
    ['pedidos', 'idContacto', 'pedidos'],
    ['cheques', 'idContactoEntrega', 'cheques que entregó'],
    ['cheques', 'idContactoDestino', 'cheques que se le dieron'],
    ['tercerizados', 'idProveedor', 'trabajos tercerizados'],
    ['papeles', 'idProveedor', 'papeles como proveedor'],
    ['insumosMovimientos', 'idProveedor', 'movimientos de insumos'],
    ['insumosPrecios', 'idProveedor', 'precios de insumos'],
];
// Datos que se completan si en el que queda están vacíos; si los dos tienen y son distintos,
// queda el del que queda y el otro se anota en las notas con esta etiqueta.
const CAMPOS_COMPLETAR = ['telefono' => 'Tel', 'celular' => 'Cel', 'correo' => 'Correo', 'cuit' => 'CUIT'];
const LARGO_NOTAS = 371;

function h($t) { return htmlspecialchars((string)$t, ENT_QUOTES); }
function vacio($v) { return trim((string)$v) === ''; }
function nombreContacto($c) { return trim($c['apellido'] . ', ' . $c['nombre'], ', '); }

function cargarContacto($conn, $id, $bloquear = false) {
    $stmt = $conn->prepare("SELECT * FROM contactos WHERE id = ?" . ($bloquear ? " FOR UPDATE" : ""));
    $stmt->bind_param('i', $id);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc();
}

function esUsuario($conn, $id) {
    $stmt = $conn->prepare("SELECT usuario, idPerfil FROM usuarios WHERE id = ?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc();
}

function contarReferencias($conn, $id) {
    $n = [];
    foreach (REFERENCIAS_CONTACTO as [$tabla, $col, $texto]) {
        $n["$tabla.$col"] = (int)$conn->query("SELECT COUNT(*) FROM $tabla WHERE $col = " . (int)$id)->fetch_row()[0];
    }
    return $n;
}

// Por qué no se pueden unir (null si se puede)
function errorUnion($conn, $queda, $seUne) {
    if (!$queda || !$seUne) return 'No se encontró alguno de los dos contactos (¿ya se unió?).';
    if ((int)$queda['id'] === (int)$seUne['id']) return 'Elegiste el mismo contacto dos veces.';
    foreach ([$queda, $seUne] as $c) {
        if ($c['esGenerico'] || (int)$c['id'] === 1) {
            return '«' . nombreContacto($c) . '» es un contacto genérico (Mostrador, Visitante…): no se une con otros.';
        }
    }
    if ($u = esUsuario($conn, (int)$seUne['id'])) {
        return '«' . nombreContacto($seUne) . "» tiene usuario para ingresar al sistema («{$u['usuario']}»): "
             . 'no puede ser el que se une. Elegilo como el que queda.';
    }
    return null;
}

// Cómo queda el contacto: [campos que cambian => valor nuevo]
function resultadoUnion($queda, $seUne) {
    $set = [];
    $notasExtra = [];
    if (vacio($queda['nombre']) && !vacio($seUne['nombre'])) {
        $set['nombre'] = $seUne['nombre'];
    }
    foreach (CAMPOS_COMPLETAR as $campo => $etiqueta) {
        if (vacio($seUne[$campo])) continue;
        if (vacio($queda[$campo])) $set[$campo] = $seUne[$campo];
        elseif (trim($seUne[$campo]) !== trim($queda[$campo])) $notasExtra[] = "$etiqueta: " . trim($seUne[$campo]);
    }
    if (!(int)$queda['tipoFactura'] && (int)$seUne['tipoFactura']) $set['tipoFactura'] = $seUne['tipoFactura'];
    foreach (['esEmpresa', 'esTercerizado'] as $campo) {
        if (!$queda[$campo] && $seUne[$campo]) $set[$campo] = 1;
    }
    if ($seUne['fechacarga'] && (!$queda['fechacarga'] || $seUne['fechacarga'] < $queda['fechacarga'])) {
        $set['fechacarga'] = $seUne['fechacarga'];
    }
    // Notas: las del que queda, las del otro si son distintas y los datos que no entraron arriba
    $notas = [];
    foreach (array_merge([$queda['notas'], $seUne['notas']], $notasExtra) as $n) {
        $n = trim((string)$n);
        if ($n !== '' && !in_array($n, $notas, true)) $notas[] = $n;
    }
    $notas = implode(' / ', $notas);
    if ($notas !== trim((string)$queda['notas'])) $set['notas'] = textoCorto($notas, LARGO_NOTAS);
    return $set;
}

$idQueda = (int)($_POST['idQueda'] ?? 0);
$idSeUne = (int)($_POST['idSeUne'] ?? 0);
$opcion = $_POST['opcion'] ?? '';

if ($opcion === 'vista') {
    $queda = cargarContacto($conn, $idQueda);
    $seUne = cargarContacto($conn, $idSeUne);
    if ($error = errorUnion($conn, $queda, $seUne)) {
        echo '<div class="alert alert-danger mb-0" data-ok="0"><i class="bi bi-x-octagon me-1"></i>' . h($error) . '</div>';
        exit;
    }
    $set = resultadoUnion($queda, $seUne);
    $resultado = array_merge($queda, $set);
    $nQueda = contarReferencias($conn, $idQueda);
    $nSeUne = contarReferencias($conn, $idSeUne);
    $siNo = fn($v) => $v ? 'sí' : '';
    $filas = [
        'Id' => fn($c) => $c['id'],
        'Apellido' => fn($c) => $c['apellido'],
        'Nombre' => fn($c) => $c['nombre'],
        'Teléfono' => fn($c) => $c['telefono'],
        'Celular' => fn($c) => $c['celular'],
        'Correo' => fn($c) => $c['correo'],
        'CUIT' => fn($c) => $c['cuit'],
        'Empresa' => fn($c) => $siNo($c['esEmpresa']),
        'Tercerizado' => fn($c) => $siNo($c['esTercerizado']),
        'Cargado' => fn($c) => $c['fechacarga'] ? date('d/m/Y', strtotime($c['fechacarga'])) : '',
        'Notas' => fn($c) => $c['notas'],
    ];
    ?>
    <div data-ok="1">
    <table class="table table-sm table-bordered align-middle mb-3">
        <thead class="table-light">
            <tr><th></th><th class="text-success">Queda</th><th class="text-danger">Se une (desaparece)</th><th class="text-primary">Cómo queda</th></tr>
        </thead>
        <tbody>
        <?php foreach ($filas as $titulo => $f): $v = $f($resultado); ?>
            <tr>
                <th class="small text-nowrap"><?php echo $titulo; ?></th>
                <td class="small"><?php echo h($f($queda)); ?></td>
                <td class="small"><?php echo h($f($seUne)); ?></td>
                <td class="small <?php echo $titulo !== 'Id' && $v !== $f($queda) ? 'fw-bold text-primary' : ''; ?>"><?php echo h($v); ?></td>
            </tr>
        <?php endforeach; ?>
        <?php foreach (REFERENCIAS_CONTACTO as [$tabla, $col, $texto]):
            $k = "$tabla.$col";
            if (!$nQueda[$k] && !$nSeUne[$k]) continue; ?>
            <tr class="table-light">
                <th class="small text-nowrap"><?php echo ucfirst($texto); ?></th>
                <td class="small"><?php echo $nQueda[$k]; ?></td>
                <td class="small"><?php echo $nSeUne[$k]; ?></td>
                <td class="small <?php echo $nSeUne[$k] ? 'fw-bold text-primary' : ''; ?>"><?php echo $nQueda[$k] + $nSeUne[$k]; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <div class="small text-muted">
        Los datos que estaban vacíos en el que queda se completan con los del otro; si los dos tenían un dato distinto,
        queda el del que queda y el otro se agrega a las notas. Después se puede corregir desde Contactos → Editar.
    </div>
    </div>
    <?php
    exit;
}

if ($opcion === 'unir') {
    // Por si contactos sumó una columna después de crear la tabla de respaldo (fuera de la transacción: ALTER la cierra)
    $tiene = array_column($conn->query("SHOW COLUMNS FROM contactosFusionados")->fetch_all(MYSQLI_ASSOC), 'Field');
    $cols = [];
    foreach ($conn->query("SHOW COLUMNS FROM contactos")->fetch_all(MYSQLI_ASSOC) as $c) {
        $cols[] = "`{$c['Field']}`";
        if (!in_array($c['Field'], $tiene, true)) $conn->query("ALTER TABLE contactosFusionados ADD COLUMN `{$c['Field']}` {$c['Type']} NULL");
    }
    $cols = implode(', ', $cols);

    $conn->begin_transaction();
    try {
        $queda = cargarContacto($conn, $idQueda, true);
        $seUne = cargarContacto($conn, $idSeUne, true);
        if ($error = errorUnion($conn, $queda, $seUne)) {
            $conn->rollback();
            echo "❌ $error";
            exit;
        }
        $set = resultadoUnion($queda, $seUne);
        $pasados = [];
        foreach (REFERENCIAS_CONTACTO as [$tabla, $col, $texto]) {
            $conn->query("UPDATE $tabla SET $col = $idQueda WHERE $col = $idSeUne");
            if ($conn->affected_rows) $pasados[] = $conn->affected_rows . " $texto";
        }
        $conn->query("UPDATE contactosFusionados SET idNuevo = $idQueda WHERE idNuevo = $idSeUne");
        $conn->query("REPLACE INTO contactosFusionados ($cols, idNuevo, fechaFusion)
                      SELECT $cols, $idQueda, NOW() FROM contactos WHERE id = $idSeUne");
        $conn->query("DELETE FROM contactos WHERE id = $idSeUne");
        if ($set) {
            $sql = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($set)));
            $stmt = $conn->prepare("UPDATE contactos SET $sql WHERE id = $idQueda");
            $valores = array_values($set);
            $stmt->bind_param(str_repeat('s', count($valores)), ...$valores);
            $stmt->execute();
        }
        $detalle = "#$idSeUne «" . nombreContacto($seUne) . "» → #$idQueda «" . nombreContacto($queda) . "»"
                 . ($pasados ? ': ' . implode(', ', $pasados) : ': no tenía nada asociado');
        registrarModificacion($conn, 'contacto', $idQueda, null, 'unir', json_encode($seUne, JSON_UNESCAPED_UNICODE),
                              textoCorto($detalle, 1000), 'Contactos repetidos');
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        echo "❌ No se pudo unir, no se cambió nada: " . h($e->getMessage());
        exit;
    }
    echo "✅ Contactos unidos. " . h($detalle) . '.';
    exit;
}

echo "❌ Opción desconocida.";
