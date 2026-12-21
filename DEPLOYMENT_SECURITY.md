# Despliegue seguro

## Requisitos obligatorios

1. Publicar Laravel con el `DocumentRoot` apuntando solamente a `public/`.
2. Servir frontend y API exclusivamente por HTTPS.
3. Usar el frontend y `/api` bajo el mismo dominio mediante proxy inverso.
4. Copiar `.env.production.example` a `.env` en el servidor y completar secretos fuera de Git.
5. Crear un usuario MySQL exclusivo sin permisos de administracion global.
6. Mantener `APP_DEBUG=false` y `APP_ENV=production`.
7. No ejecutar `ng serve` ni `php artisan serve` en produccion.

## Comandos de despliegue

```bash
composer install --no-dev --classmap-authoritative
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan storage:link
```

Publicar el contenido de `dist/front-pollo-fresco/browser` generado por `npm run build`.

## Tareas programadas

Configurar cada minuto el programador de Laravel:

```cron
* * * * * php /ruta/backend/artisan schedule:run > /dev/null 2>&1
```

El programador elimina tokens vencidos y genera respaldos diarios, semanales y mensuales.

## Respaldos

- Configurar `BACKUP_OFFSITE_DISK=s3` o un disco remoto equivalente.
- Usar credenciales diferentes a las del servidor web.
- Activar versionado o retencion inmutable en el proveedor.
- Probar una restauracion al menos una vez al mes.

## Operacion

- El acceso como administrador exige el codigo de seguridad enviado por correo, salvo en un dispositivo confiable vigente.
- Guardar los codigos de recuperacion fuera del servidor.
- No compartir cuentas entre trabajadores.
- Revocar y reemplazar inmediatamente cualquier secreto expuesto.
- Revisar periodicamente `auditorias_seguridad` y los logs del servidor.

## Instalación limpia

Usar PHP 8.4.1 o superior de la rama 8, Composer 2 actualizado y el cliente mysql en el PATH.
En una base vacía, Laravel carga database/schema/mysql-schema.sql y continúa con las migraciones.
El esquema solo contiene las definiciones y el registro de las migraciones iniciales.
No importar volcados de operación para crear una instalación nueva.

El comando interactivo php artisan admin:crear-inicial permite dar de alta al primer administrador.
Solicita la contraseña sin mostrarla y rechaza la operación si existe algún usuario.
El seeder solo completa los catálogos de roles y estados. Para una cuenta existente utilizar
el cambio de contraseña o la recuperación por correo. El cambio cierra las demás sesiones.

## Pruebas locales

Crear una base vacía pollo_fresco_testing y un usuario exclusivo con permisos solo sobre ella.
Copiar .env.testing.example como .env.testing en el backend y configurar la conexión local.
Comprobar que no exista caché de configuración y que el cliente mysql esté disponible.
En Windows con XAMPP se puede añadir C:\xampp\mysql\bin al PATH de la terminal de pruebas.

    php artisan migrate --env=testing --no-interaction
    php vendor/bin/phpunit

No ejecutar migraciones de pruebas si falta .env.testing. En CI se usan una instancia
temporal y credenciales exclusivas del servicio local.
