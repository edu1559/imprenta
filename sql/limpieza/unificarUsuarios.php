<?php
// Unifica usuarios repetidos: el usuario importado del sistema viejo (sin contacto)
// y el que se creó en el sistema nuevo para la misma persona.
//
//   php sql/limpieza/unificarUsuarios.php             solo muestra lo que haría
//   php sql/limpieza/unificarUsuarios.php --aplicar   modifica la base
//
// Acordado el 6/10/2026: los pedidos y pagos que cargó el usuario viejo pasan al
// nuevo, y el viejo se borra con sus permisos (el "rodri" viejo era Administrador:
// así deja de poder ingresar). El perfil del nuevo no cambia.
// Antes de borrar, el usuario viejo, sus permisos y los ids de pedidos y pagos que
// se movieron quedan en la tabla usuariosUnificados. Se puede correr más de una vez:
// si el usuario viejo ya no existe, no hace nada.
require __DIR__ . '/comun.php';

// id viejo => id nuevo
const UNIFICAR = [
    9189 => 9482,   // dani  → Vargas Daniela
    9    => 5982,   // rodri → Otero Rodrigo
];

$usuario = fn($id) => $conn->query("SELECT u.*, c.apellido, c.nombre FROM usuarios u
                                    LEFT JOIN contactos c ON c.id = u.id WHERE u.id = " . (int)$id)->fetch_assoc();
$ids = fn($tabla, $id) => array_map('intval', array_column(
    $conn->query("SELECT id FROM $tabla WHERE idUsuario = " . (int)$id . " ORDER BY id")->fetch_all(MYSQLI_ASSOC), 'id'));

$tareas = [];
foreach (UNIFICAR as $viejo => $nuevo) {
    $uViejo = $usuario($viejo);
    $uNuevo = $usuario($nuevo);
    if (!$uViejo) { echo "Usuario $viejo: ya no existe, nada que hacer.\n"; continue; }
    if (!$uNuevo) { echo "Usuario $nuevo (destino de $viejo) no existe: no se toca.\n"; continue; }
    if ($uViejo['usuario'] !== $uNuevo['usuario']) {
        echo "Usuario $viejo ({$uViejo['usuario']}) y $nuevo ({$uNuevo['usuario']}) no tienen el mismo nombre: no se toca.\n";
        continue;
    }
    $t = ['viejo' => $uViejo, 'nuevo' => $uNuevo, 'pedidos' => $ids('pedidos', $viejo), 'pagos' => $ids('pagos', $viejo),
          'permisos' => $conn->query("SELECT * FROM permisos WHERE idUsuario = $viejo")->fetch_all(MYSQLI_ASSOC)];
    $tareas[] = $t;
    printf("\"%s\": %d (sin contacto, perfil %d) → %d (%s %s, perfil %d): %d pedidos y %d pagos pasan al nuevo; se borran el usuario viejo y sus %d permisos.\n",
        $uViejo['usuario'], $viejo, $uViejo['idPerfil'], $nuevo, $uNuevo['apellido'], $uNuevo['nombre'], $uNuevo['idPerfil'],
        count($t['pedidos']), count($t['pagos']), count($t['permisos']));
}

if (!$aplicar) {
    echo "\nNo se modificó nada. Para aplicar, repetir el comando agregando --aplicar\n";
    exit;
}
if (!$tareas) exit;

$conn->query("CREATE TABLE IF NOT EXISTS usuariosUnificados (
    id INT AUTO_INCREMENT PRIMARY KEY,
    fecha DATETIME NOT NULL,
    idViejo INT NOT NULL,
    idNuevo INT NOT NULL,
    usuarioViejo TEXT,
    permisos TEXT,
    pedidos MEDIUMTEXT,
    pagos MEDIUMTEXT)");

$conn->begin_transaction();
foreach ($tareas as $t) {
    $viejo = (int)$t['viejo']['id'];
    $nuevo = (int)$t['nuevo']['id'];
    $respaldo = $conn->prepare("INSERT INTO usuariosUnificados (fecha, idViejo, idNuevo, usuarioViejo, permisos, pedidos, pagos)
                                VALUES (NOW(), ?, ?, ?, ?, ?, ?)");
    $datos = [json_encode($t['viejo']), json_encode($t['permisos']), json_encode($t['pedidos']), json_encode($t['pagos'])];
    $respaldo->bind_param('iissss', $viejo, $nuevo, ...$datos);
    $respaldo->execute();

    $conn->query("UPDATE pedidos SET idUsuario = $nuevo WHERE idUsuario = $viejo");
    $pedidos = $conn->affected_rows;
    $conn->query("UPDATE pagos SET idUsuario = $nuevo WHERE idUsuario = $viejo");
    $pagos = $conn->affected_rows;
    $conn->query("DELETE FROM permisos WHERE idUsuario = $viejo");
    $conn->query("DELETE FROM usuarios WHERE id = $viejo");
    echo "\"{$t['viejo']['usuario']}\": $pedidos pedidos y $pagos pagos pasados a $nuevo, usuario $viejo borrado.\n";
}
$conn->commit();
