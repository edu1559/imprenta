<?php
// Contactos → Unir contactos: para clientes o proveedores cargados más de una vez.
// Se elige el que queda y el que se une; antes de confirmar se ven los datos de los dos y
// cómo queda. La unión la hace ajaxUnirContactos.php. Solo administradores.
include_once(__DIR__ . '/../sesion.php');
exigirPermisoPagina('contactos/unirContactos.php');
include_once(__DIR__ . '/../conexion.php');
include_once(__DIR__ . '/../auditoria.php');
$conn = conectar();

if (!esAdministrador($conn)) {
    die('<div class="container p-4"><div class="alert alert-warning">Solo un administrador puede unir contactos.</div></div>');
}

$ultimas = mysqli_fetch_all(mysqli_query($conn, "SELECT m.fecha, m.valorNuevo, u.usuario FROM modificaciones m
    LEFT JOIN usuarios u ON u.id = m.idUsuario
    WHERE m.entidad = 'contacto' AND m.accion = 'unir' ORDER BY m.id DESC LIMIT 15"), MYSQLI_ASSOC);
?>

<div class="container py-3">
    <div class="bg-white p-3 shadow-sm rounded mb-3">
        <h3 class="text-success mb-0 fw-bold"><i class="bi bi-people-fill me-2"></i>Unir contactos</h3>
        <small class="text-muted">Para un cliente o proveedor que está cargado más de una vez: todo lo del que se une
            (pedidos, cheques, tercerizados…) pasa al que queda, y el que se une desaparece.</small>
    </div>

    <div class="card border-0 shadow-sm mb-3">
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label fw-bold text-success">Contacto que queda</label>
                    <select id="unirQueda" class="form-select"></select>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-bold text-danger">Contacto que se une (desaparece)</label>
                    <select id="unirSeUne" class="form-select"></select>
                </div>
            </div>
            <div class="mt-2">
                <button class="btn btn-sm btn-outline-secondary" id="btnUnirInvertir" title="Cambiar cuál queda">
                    <i class="bi bi-arrow-left-right me-1"></i>Invertir
                </button>
            </div>
            <div id="unirVista" class="mt-3"></div>
            <div class="text-end">
                <button class="btn btn-danger d-none" id="btnUnir"><i class="bi bi-intersect me-1"></i>Unir contactos</button>
            </div>
        </div>
    </div>

    <?php if ($ultimas): ?>
    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <h6 class="fw-bold">Últimas uniones</h6>
            <table class="table table-sm mb-0">
                <?php foreach ($ultimas as $u): ?>
                    <tr>
                        <td class="small text-nowrap"><?php echo date('d/m/y H:i', strtotime($u['fecha'])); ?></td>
                        <td class="small"><?php echo htmlspecialchars($u['usuario'] ?? ''); ?></td>
                        <td class="small"><?php echo htmlspecialchars($u['valorNuevo']); ?></td>
                    </tr>
                <?php endforeach; ?>
            </table>
        </div>
    </div>
    <?php endif; ?>
</div>

<script>
(function() {
    function buscador($sel, texto) {
        $sel.select2({
            width: '100%',
            placeholder: texto,
            allowClear: true,
            minimumInputLength: 3,
            ajax: {
                url: 'contactos/buscarContactos.php', dataType: 'json', delay: 250,
                data: function(params) { return { q: params.term }; },
                processResults: function(data) {
                    return { results: data.filter(function(c) { return c.id !== 'NEW'; }).map(function(c) {
                        return { id: c.id, text: c.text + ' (#' + c.id + ', ' + c.pedidos + ' pedidos' + (c.telefono ? ', ' + c.telefono : '') + ')' };
                    }) };
                }
            }
        });
    }
    buscador($('#unirQueda'), 'Buscar el que queda (3 letras)...');
    buscador($('#unirSeUne'), 'Buscar el repetido (3 letras)...');

    function vista() {
        let q = $('#unirQueda').val(), u = $('#unirSeUne').val();
        $('#btnUnir').addClass('d-none');
        if (!q || !u) { $('#unirVista').empty(); return; }
        $('#unirVista').html('<div class="text-muted small">Cargando…</div>');
        $.post('contactos/ajaxUnirContactos.php', { opcion: 'vista', idQueda: q, idSeUne: u }, function(r) {
            $('#unirVista').html(r);
            if ($('#unirVista [data-ok="1"]').length) $('#btnUnir').removeClass('d-none');
        }).fail(function(x) { $('#unirVista').html('<div class="alert alert-danger">' + (x.responseText || 'Error del servidor.') + '</div>'); });
    }
    $('#unirQueda, #unirSeUne').on('change', vista);

    $('#btnUnirInvertir').click(function() {
        let q = $('#unirQueda').select2('data')[0], u = $('#unirSeUne').select2('data')[0];
        $('#unirQueda').empty(); $('#unirSeUne').empty();
        if (u && u.id) $('#unirQueda').append(new Option(u.text, u.id, true, true));
        if (q && q.id) $('#unirSeUne').append(new Option(q.text, q.id, true, true));
        vista();
    });

    $('#btnUnir').click(function() {
        let q = $('#unirQueda').select2('data')[0], u = $('#unirSeUne').select2('data')[0];
        if (!confirm('¿Unir «' + u.text + '» a «' + q.text + '»?\n\nTodo lo de «' + u.text + '» pasa al otro y ese contacto desaparece.')) return;
        let $btn = $(this).prop('disabled', true);
        $.post('contactos/ajaxUnirContactos.php', { opcion: 'unir', idQueda: q.id, idSeUne: u.id }, function(r) {
            alert($('<div>').html(r).text().trim());
            $btn.prop('disabled', false);
            if (r.trim().indexOf('✅') === 0) $('#contenido').load('contactos/unirContactos.php');
        }).fail(function(x) {
            alert(x.responseText || 'Error del servidor: no se unió.');
            $btn.prop('disabled', false);
        });
    });
})();
</script>
