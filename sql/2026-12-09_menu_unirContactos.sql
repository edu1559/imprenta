-- Menú Contactos → Unir contactos (contactos/unirContactos.php), para los administradores.
-- Correr una sola vez.
INSERT INTO menu (nombre, pagina, padre, orden, activo) VALUES ('unir contactos', 'contactos/unirContactos.php', 4, 3, 1);
INSERT INTO permisos (idUsuario, idMenu)
    SELECT u.id, LAST_INSERT_ID() FROM usuarios u WHERE u.idPerfil = 1;
