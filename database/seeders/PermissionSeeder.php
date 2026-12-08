<?php

namespace Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

/**
 * PermissionSeeder
 *
 * Crea exactamente los permisos que usan las rutas (`permission:`), las policies,
 * el menú (MenuSeeder) y los controllers. Nombre: `recurso.accion`.
 *
 * Un test (tests/Feature/Authorization/PermissionCatalogTest.php) compara esta
 * lista con lo que usa el código: si añades un permiso a una ruta o policy, añádelo
 * aquí, y viceversa. Los proyectos derivados añaden aquí los suyos.
 *
 * Idempotente: firstOrCreate por (name, guard_name); no pisa display_name ni
 * description editados después. Solo crea permisos; quién los tiene lo decide RoleSeeder.
 */
class PermissionSeeder extends Seeder
{
    /**
     * @return array<int, array{name: string, display_name: string, description: string}>
     */
    public static function catalog(): array
    {
        return [
            // Usuarios
            ['name' => 'users.read', 'display_name' => 'Ver Usuarios', 'description' => 'Permite ver el listado y el detalle de usuarios'],
            ['name' => 'users.create', 'display_name' => 'Crear Usuarios', 'description' => 'Permite crear nuevos usuarios'],
            ['name' => 'users.update', 'display_name' => 'Actualizar Usuarios', 'description' => 'Permite editar los datos de otros usuarios'],
            ['name' => 'users.delete', 'display_name' => 'Eliminar Usuarios', 'description' => 'Permite eliminar usuarios'],
            ['name' => 'users.restore', 'display_name' => 'Restaurar Usuarios', 'description' => 'Permite restaurar usuarios eliminados'],
            ['name' => 'users.export', 'display_name' => 'Exportar Usuarios', 'description' => 'Permite exportar usuarios a CSV/XLSX y consultar sus propias exportaciones'], // module:export-import
            ['name' => 'users.import', 'display_name' => 'Importar Usuarios', 'description' => 'Permite importar usuarios desde CSV/XLSX con vista previa'], // module:export-import
            ['name' => 'users.manage-roles', 'display_name' => 'Gestionar Roles de Usuarios', 'description' => 'Permite asignar y quitar roles a usuarios'],

            // Roles
            ['name' => 'roles.read', 'display_name' => 'Ver Roles', 'description' => 'Permite ver el listado y el detalle de roles'],
            ['name' => 'roles.create', 'display_name' => 'Crear Roles', 'description' => 'Permite crear nuevos roles'],
            ['name' => 'roles.update', 'display_name' => 'Actualizar Roles', 'description' => 'Permite editar los datos de un rol'],
            ['name' => 'roles.delete', 'display_name' => 'Eliminar Roles', 'description' => 'Permite eliminar roles'],
            ['name' => 'roles.manage-permissions', 'display_name' => 'Gestionar Permisos de Roles', 'description' => 'Permite asignar y quitar permisos a roles'],

            // Permisos
            ['name' => 'permissions.read', 'display_name' => 'Ver Permisos', 'description' => 'Permite ver el listado y el detalle de permisos'],
            ['name' => 'permissions.create', 'display_name' => 'Crear Permisos', 'description' => 'Permite crear nuevos permisos'],
            ['name' => 'permissions.update', 'display_name' => 'Actualizar Permisos', 'description' => 'Permite editar permisos'],
            ['name' => 'permissions.delete', 'display_name' => 'Eliminar Permisos', 'description' => 'Permite eliminar permisos'],

            // Archivos
            ['name' => 'files.manage', 'display_name' => 'Gestionar Archivos de Otros', 'description' => 'Permite ver, descargar, editar y borrar los archivos de otros usuarios (los propios no lo necesitan)'],
            ['name' => 'api-keys.manage', 'display_name' => 'Gestionar API Keys', 'description' => 'Permite crear y rotar API Keys propias; cada scope debe ser un permiso que ya tiene (el comodín * solo un admin)'],

            // Correo
            ['name' => 'mail.manage', 'display_name' => 'Gestionar Correo', 'description' => 'Permite administrar proveedores, cuentas, plantillas y ajustes de correo'],
            ['name' => 'mail.suppressions', 'display_name' => 'Gestionar Supresión de Correo', 'description' => 'Permite ver, añadir y quitar direcciones de la lista de supresión (rebotes, quejas)'],
            ['name' => 'mail.logs', 'display_name' => 'Ver Historial de Correo', 'description' => 'Permite consultar el historial y las estadísticas de correos enviados'],

            // Seguridad
            ['name' => 'security.audit', 'display_name' => 'Auditoría de Seguridad', 'description' => 'Permite lanzar y consultar escaneos de seguridad'],
            ['name' => 'security.blacklist', 'display_name' => 'Gestionar Lista de Bloqueo', 'description' => 'Permite bloquear y desbloquear identidades (correo, documento, usuario)'],

            // Menú
            ['name' => 'menu.manage', 'display_name' => 'Gestionar Menú', 'description' => 'Permite configurar los ítems del menú y su visibilidad'],

            // IA
            ['name' => 'llm.manage', 'display_name' => 'Gestionar IA', 'description' => 'Permite configurar las áreas y modelos de IA'], // module:llm
            ['name' => 'llm.logs', 'display_name' => 'Ver Auditoría de IA', 'description' => 'Permite consultar el consumo y la auditoría de las llamadas a IA'], // module:llm

            // Asistente de documentación (docs/docs-assistant.md): cada pregunta consume cuota de IA
            ['name' => 'docs.ask', 'display_name' => 'Preguntar al Asistente de Documentación', 'description' => 'Permite hacer preguntas al asistente de documentación (consume cuota de IA)'], // module:docs-assistant

            // Multiempresa (docs/multi-tenancy.md)
            ['name' => 'tenants.access-any', 'display_name' => 'Acceder a Cualquier Tenant', 'description' => 'Permite entrar en cualquier tenant activo sin ser miembro (soporte de plataforma)'],

            ['name' => 'tenant-settings.manage', 'display_name' => 'Gestionar Ajustes del Tenant', 'description' => 'Permite cambiar los ajustes de la empresa activa (idioma, zona horaria y moneda por defecto)'],
            ['name' => 'tenant-members.read', 'display_name' => 'Ver Miembros del Tenant', 'description' => 'Permite listar los miembros de la empresa activa'],
            ['name' => 'tenant-members.export', 'display_name' => 'Exportar Miembros del Tenant', 'description' => 'Permite exportar a CSV/XLSX los miembros de la empresa activa'], // module:export-import
            ['name' => 'tenant-members.manage', 'display_name' => 'Gestionar Miembros del Tenant', 'description' => 'Permite cambiar el rol, suspender, reactivar y quitar miembros de la empresa activa'],
            ['name' => 'tenant-invitations.manage', 'display_name' => 'Gestionar Invitaciones del Tenant', 'description' => 'Permite listar, crear, reenviar y revocar invitaciones a la empresa activa'],
            // Ajustes, flags y límites (docs/settings-and-flags.md)
            ['name' => 'tenant-settings.read', 'display_name' => 'Ver Ajustes del Tenant', 'description' => 'Permite ver los ajustes, features y límites del tenant activo'],
            ['name' => 'feature-flags.read', 'display_name' => 'Ver Feature Flags', 'description' => 'Permite ver las feature flags de plataforma y sus overrides'],
            ['name' => 'feature-flags.manage', 'display_name' => 'Gestionar Feature Flags', 'description' => 'Permite activar flags, fijar porcentajes y overrides por tenant/usuario'],
            ['name' => 'plan-limits.manage', 'display_name' => 'Gestionar Planes y Límites', 'description' => 'Permite asignar el plan y sobrescribir límites de un tenant'],

            // Auditoría de negocio (docs/audit.md)
            ['name' => 'tenant-audit.read', 'display_name' => 'Ver Auditoría del Tenant', 'description' => 'Permite ver y exportar la auditoría de la empresa activa'],
            ['name' => 'audit.read', 'display_name' => 'Ver Auditoría de la Plataforma', 'description' => 'Permite ver y exportar la auditoría de todas las empresas'],
            ['name' => 'legal-documents.read', 'display_name' => 'Ver Documentos Legales', 'description' => 'Permite ver todas las versiones de los documentos legales'], // module:privacy
            ['name' => 'legal-documents.manage', 'display_name' => 'Publicar Documentos Legales', 'description' => 'Permite publicar versiones de términos, privacidad y otros documentos legales'], // module:privacy

            // Impersonación de soporte y modo mantenimiento (docs/impersonation.md, docs/maintenance-mode.md)
            ['name' => 'users.impersonate', 'display_name' => 'Impersonar Usuarios', 'description' => 'Permite actuar como otro usuario (soporte), con motivo obligatorio y auditado'], // module:impersonation
            ['name' => 'maintenance.manage', 'display_name' => 'Gestionar Modo Mantenimiento', 'description' => 'Permite activar y desactivar el modo mantenimiento de la API'], // module:maintenance

            // Facturación y suscripciones (docs/billing.md)
            ['name' => 'tenant-billing.read', 'display_name' => 'Ver Facturación del Tenant', 'description' => 'Permite ver la suscripción, el método de pago y las facturas de la empresa activa'], // module:billing
            ['name' => 'tenant-billing.manage', 'display_name' => 'Gestionar Facturación del Tenant', 'description' => 'Permite contratar, cambiar de plan, cancelar, reanudar, pagar facturas y cambiar el método de pago de la empresa activa'], // module:billing
            ['name' => 'billing.manage', 'display_name' => 'Gestionar Facturación de la Plataforma', 'description' => 'Permite marcar facturas como pagadas a mano y conceder periodos gratis a cualquier empresa'], // module:billing
            // Empresas desde el back-office (plataforma)
            ['name' => 'tenants.read', 'display_name' => 'Ver Empresas', 'description' => 'Permite listar y ver las empresas (tenants) de la plataforma, sus miembros e invitaciones'], // module:backoffice
            ['name' => 'tenants.manage', 'display_name' => 'Gestionar Empresas', 'description' => 'Permite suspender y reactivar empresas, con motivo obligatorio y auditado'], // module:backoffice

            // Back-office (Filament, opcional): ver docs/backoffice.md
            ['name' => 'backoffice.access', 'display_name' => 'Acceder al Back-office', 'description' => 'Permite entrar al panel interno (Filament); además exige MFA. Cada recurso pide sus propios permisos'], // module:backoffice

            // Sistema
            ['name' => 'system.settings', 'display_name' => 'Gestionar Configuración', 'description' => 'Permite ver la sección de configuración del sistema en el menú'],
            ['name' => 'system.logs', 'display_name' => 'Ver Logs', 'description' => 'Permite ver los logs de actividad, API y seguridad'],
            ['name' => 'system.logs-delete', 'display_name' => 'Borrar Logs', 'description' => 'Permite borrar los logs de actividad, API y seguridad'],
        ];
    }

    public function run(): void
    {
        foreach (self::catalog() as $permission) {
            [$resource, $action] = explode('.', $permission['name'], 2);

            Permission::firstOrCreate(
                ['name' => $permission['name'], 'guard_name' => 'api'],
                [
                    'display_name' => $permission['display_name'],
                    'description' => $permission['description'],
                    'resource' => $resource,
                    'action' => $action,
                ]
            );
        }

        // Los seeders corren sin eventos de modelo: hay que vaciar la caché de Spatie a mano.
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->command?->info('Permisos base: '.count(self::catalog()));
    }
}
