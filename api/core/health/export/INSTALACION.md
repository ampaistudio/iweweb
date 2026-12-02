# Restaurar iWE Web en otro hosting

1. Prepará un sitio Apache o LiteSpeed con HTTPS, reescrituras, PHP 8.3 o compatible, PDO MySQL, mbstring y ZIP. Creá una base MySQL vacía y un usuario nuevo.
2. Extraé el ZIP y copiá el contenido de `public_html/` al document root, incluidos los archivos ocultos. Guardá `privado/` fuera del document root.
3. Importá `privado/database.sql` a la base nueva. El SQL ya contiene el esquema, el contenido y el historial disponible. Los SQL de `privado/migrations/` se incluyen como referencia.
4. Usá `privado/config.example.php` como base de `public_html/api/config/config.local.php`. Indicá el origen HTTPS definitivo, un slug nuevo para el panel, los datos de la base nueva y una ruta privada de respaldos. Verificá que PHP pueda escribir en `api/uploads/` y en la carpeta de respaldos. Actualizá la URL del sitemap en `robots.txt` y configurá el remitente y las integraciones que vayas a usar.
5. Creá un administrador nuevo desde la terminal del hosting. Las cuentas anteriores conservan sus identificadores para mantener referencias editoriales y quedan inhabilitadas para iniciar sesión. El comando lee una contraseña nueva de entre 16 y 72 bytes por la entrada estándar.

   ```sh
   stty -echo
   php privado/crear-admin.php /ruta/al/document-root admin@tu-dominio
   stty echo
   ```

6. Abrí portada, catálogo, ficha, imagen, `/sitemap.xml` y el panel. Iniciá sesión y comprobá el diagnóstico. Verificá también que `/api/config/config.local.php` devuelve acceso denegado. Podés comprobar los archivos del ZIP con `sha256sum -c privado/MANIFIESTO.sha256` antes de configurar el sitio.

La exportación lleva los builds instalados y el contenido del CMS. Si el sitio de origen tiene las fuentes del actualizador, se incluyen en `privado/fuentes/`. Para habilitarlo en destino, instalá Python 3.12, Node, npm y Chromium con Playwright, verificá PHP CLI con PDO SQLite, configurá las variables del ejecutor y programá `privado/fuentes/scripts/local-maintenance.py --site-root /ruta/al/document-root --scheduled` en cron. Dejá el actualizador apagado hasta comprobar el ciclo en el nuevo dominio.
