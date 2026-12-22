# Boleo

Portal de administracion condominal construido con Laravel.

## Modulos principales

- Login, alta de cuentas por administrador y recuperacion de cuenta
- Dashboard administrativo
- Unidades y residentes
- Cobranza, pagos, estado de cuenta y PDFs
- Amenidades y reservas
- Mantenimiento, tareas, gastos y proveedores
- Configuracion del condominio y roles de acceso

## Desarrollo local

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan security:create-admin tu-correo@example.com
npm install
php artisan serve
```

Para usar HTTP en desarrollo local, configura `APP_ENV=local`, `APP_URL=http://localhost:8000` y `SESSION_SECURE_COOKIE=false` en `.env`.

## Deploy en Railway

Este repositorio ya incluye configuracion para Railway:

- `nixpacks.toml`
- `railway-start.sh`

Variables recomendadas:

```env
APP_NAME=Boleo
APP_ENV=production
APP_DEBUG=false
APP_URL=https://tu-dominio.up.railway.app
DB_CONNECTION=sqlite
DB_DATABASE=/data/database.sqlite
FILESYSTEM_PUBLIC_ROOT=/data/storage/public
FILESYSTEM_DOCUMENTS_ROOT=/data/storage/documents
FILESYSTEM_PRIVATE_ROOT=/data/storage/private
FILESYSTEM_DISK=documents
SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
SESSION_LIFETIME=120
CACHE_STORE=file
QUEUE_CONNECTION=sync
LOG_CHANNEL=stack
EXTERNAL_QUOTE_API_TOKEN=token-largo-y-secreto
```

Para conservar la informacion entre commits, deploys o actualizaciones, Railway debe tener un volumen persistente montado en `/data`.

La base de datos se guarda en:

```env
DB_DATABASE=/data/database.sqlite
```

Los respaldos de base de datos se guardan en:

```env
DB_BACKUP_PATH=/data/backups
DB_BACKUP_KEEP=14
DB_BACKUP_URL=${{Postgres.DATABASE_URL}}
```

Los PDFs y archivos adjuntos se guardan en:

```env
FILESYSTEM_DOCUMENTS_ROOT=/data/storage/documents
FILESYSTEM_PRIVATE_ROOT=/data/storage/private
```

El script `railway-start.sh` ejecuta migraciones, retira el enlace `public/storage` y traslada los archivos heredados de `FILESYSTEM_PUBLIC_ROOT` al disco privado `documents`. Verifica cada copia antes de retirar el original; un conflicto detiene el arranque. Las descargas pasan por los controladores con permisos o por enlaces firmados. No ejecutes `storage:link`. Si no existe un volumen montado en `/data`, Railway usara almacenamiento del contenedor y los datos podrian perderse al reconstruir la imagen.

### Actualizacion de seguridad de diciembre de 2026

El registro publico esta cerrado. Los administradores crean las cuentas desde Altas; los auxiliares autorizados conservan lectura global de los condominios, PDFs y reservas. Las cuentas con rol residente no pueden abrir las pantallas administrativas ni sus descargas, que contienen datos de multiples unidades. Un portal individual para residentes requiere vistas y permisos propios.

La migracion invalida las sesiones y los tokens de "Recordarme" anteriores. Las cuentas auxiliares existentes requieren revision: un administrador debe editar y guardar cada cuenta autorizada en Altas. No se aprueban automaticamente porque las cuentas creadas por registro publico no se distinguian de las creadas por administradores.

Se conserva por solicitud expresa el acceso de recuperacion con las credenciales fijas originales del administrador. Si la autenticacion normal falla, esa combinacion puede crear la cuenta o restablecer su contraseña y permitir el acceso. Cambiar la contraseña no desactiva este mecanismo: quien conozca las credenciales fijas conserva acceso administrativo. Este riesgo sigue abierto y las auditorias de dependencias no lo detectan.

La migracion conserva las contraseñas administrativas. Para asignarle una contraseña nueva mediante consola, ejecuta en el contenedor de la aplicacion:

```bash
php artisan security:create-admin admin@boleo.mx --reset-password
```

El comando solicita y confirma la contraseña sin mostrarla, exige al menos 12 caracteres y revoca sesiones y tokens anteriores. Para una instalacion nueva, usa `security:create-admin tu-correo@example.com` sin `--reset-password`. El seeder ya no crea cuentas con credenciales fijas.

Las dependencias corregidas estan fijadas en `composer.lock` y `package-lock.json`; despliega con `composer install` y `npm ci`. SheetJS se instala desde su [distribucion oficial](https://docs.sheetjs.com/docs/getting-started/installation/nodejs/) porque npm mantiene una version antigua vulnerable. Verifica antes de publicar:

```bash
composer audit --locked
npm audit
php artisan test
npm run build
```

## Respaldo de base de datos

La app actualmente usa SQLite en el volumen persistente de Railway. Para generar un respaldo manual:

```bash
php artisan db:backup
```

El comando crea un archivo `.zip` con la base de datos y un `manifest.json` sin contrasenas. Por defecto conserva los 14 respaldos mas recientes; puede cambiarse con `DB_BACKUP_KEEP` o con:

```bash
php artisan db:backup --keep=30
```

Para Railway, configura `DB_BACKUP_PATH=/data/backups` para que los respaldos queden dentro del volumen persistente. Si mas adelante se migra a MariaDB/MySQL o PostgreSQL, el mismo comando funciona con `DB_CONNECTION=mariadb`, `DB_CONNECTION=mysql` o `DB_CONNECTION=pgsql`; en esos casos el contenedor debe tener disponible `mariadb-dump`/`mysqldump` o `pg_dump`.

Si se va a cambiar de motor, PostgreSQL es la opcion recomendada para esta app por estabilidad operativa y buen soporte administrado. MariaDB tambien es viable, pero no es necesario migrar solo para tener respaldos.

Para usar PostgreSQL como respaldo secundario sin cambiar la base principal:

```bash
php artisan db:backup-postgres --force
```

Ese comando mantiene `DB_CONNECTION=sqlite`, ejecuta las migraciones en la conexion `backup_pgsql` y sincroniza las tablas actuales hacia PostgreSQL. En Railway debe configurarse `DB_BACKUP_URL=${{Postgres.DATABASE_URL}}` en el servicio `Boleo`.

## Endpoint del Formulario Boleo

El sistema expone un endpoint JSON para que el website registre consultas del Formulario Boleo:

```http
POST /api/v1/solicitudes-cotizacion
Authorization: Bearer ${EXTERNAL_QUOTE_API_TOKEN}
Content-Type: application/json
```

Payload:

```json
{
  "nombre_cliente": "Laura Nieto",
  "correo_cliente": "laura@example.com",
  "telefono_cliente": "5512345678",
  "ubicacion_inmueble": "Av. Paseo de la Reforma 123, CDMX",
  "presupuesto_mensual": "$25,000 - $30,000",
  "cuenta_con_administracion": true,
  "cuenta_con_certificacion_prosoc": false,
  "cantidad_departamentos": "24",
  "comentario": "Requiere propuesta de administracion mensual.",
  "fecha_consulta": "2026-07-30 10:45",
  "source": "Website Form"
}
```

Respuesta exitosa:

```json
{
  "ok": true,
  "folio": "COT-2026-000001",
  "status": "received"
}
```
