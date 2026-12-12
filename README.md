# Sistema de Gestión de Compras

Aplicación web en **PHP 8 + MariaDB/MySQL + Bootstrap 5** para la gestión integral de catálogos, solicitudes internas de artículos, órdenes de compra, recepciones de mercancía con control de inventario, consultas avanzadas, reportes con exportación CSV y control de acceso basado en roles.

---

## Requisitos previos

- **XAMPP** (o entorno equivalente con **PHP 8.0+**, **Apache** y **MariaDB 10.4+ / MySQL 8+**).
- Extensión PHP **`pdo_mysql`** habilitada.
- Conexión a internet para cargar Bootstrap 5.3.3 y Bootstrap Icons desde CDN.

---

## Instalación y configuración

1. **Clonar o copiar el proyecto:**
   - Para servirlo con Apache de XAMPP, coloque la carpeta `compras` dentro de `C:\xampp\htdocs\compras`.
   - También puede ejecutarse directamente desde la carpeta del repositorio usando el servidor embebido de PHP.

2. **Crear la base de datos:**
   - Inicie **MySQL** en XAMPP.
   - Cree la base de datos e importe el esquema oficial ejecutando [compras/database.sql](compras/database.sql) desde phpMyAdmin o desde la terminal:
     ```bash
     mysql -u root < compras/database.sql
     ```
   - Esto crea las 14 tablas del sistema (`departamentos`, `empleados`, `articulos`, `proveedores`, `solicitudes`, `solicitud_detalles`, `ordenes_compra`, `orden_detalles`, `recepciones`, `recepcion_detalles`, `usuarios`, `login_intentos`, `email_verificaciones`, `registro_intentos`) junto con los catálogos iniciales básicos.

3. **Configuración de conexión y correo Gmail SMTP (recomendado):**
   - Por defecto, [compras/config.php](compras/config.php) se conecta a `localhost:3306`, base de datos `compras`, usuario `root` sin contraseña (configuración estándar de XAMPP).
   - Para configurar la base de datos o el envío de correos de verificación mediante **Gmail SMTP + PHPMailer** sin exponer credenciales en el repositorio, copie [compras/config.local.example.php](compras/config.local.example.php) como `compras/config.local.php` (excluido por `.gitignore`) y complete sus datos:
     ```php
     <?php
     return [
         'host' => 'localhost',
         'port' => 3306,
         'dbname' => 'compras',
         'user' => 'root',
         'pass' => '',
         'mail' => [
             'smtp_host'       => 'smtp.gmail.com',
             'smtp_port'       => 587,
             'smtp_encryption' => 'tls',
             'smtp_user'       => 'su_correo@gmail.com',
             'smtp_pass'       => 'su_app_password_de_16_caracteres',
             'from_email'      => 'su_correo@gmail.com',
             'from_name'       => 'Sistema de Gestión de Compras',
             'app_url'         => 'http://localhost:8000',
         ],
     ];
     ```
   - **Cómo generar la contraseña de aplicación de Google (App Password):**
     1. Active la **Verificación en 2 pasos** en su cuenta de Google (*Cuenta de Google → Seguridad*).
     2. Entre en *Seguridad → Contraseñas de aplicaciones* (o busque *"Contraseñas de aplicaciones"* en la barra de búsqueda de su cuenta de Google).
     3. Cree una nueva contraseña de aplicación (ej. nombre `SistemaCompras`) y copie los 16 caracteres generados en `'smtp_pass'` dentro de `compras/config.local.php`.
     4. Ajuste `'app_url'` según la URL donde se ejecute la aplicación (por ejemplo `http://localhost:8000` o `http://localhost/compras`).

---

## Creación segura del primer Administrador

Por seguridad, el sistema **no incluye contraseñas predeterminadas ni cuentas administrativas fijas**. El primer usuario `Administrador` debe crearse únicamente desde la línea de comandos (CLI) del servidor antes del primer inicio de sesión:

```bash
php compras/setup_admin.php
```

Opcionalmente puede personalizar el nombre de usuario, nombre completo o correo:

```bash
php compras/setup_admin.php --username=admin --nombre="Administrador Principal" --email=admin@ejemplo.com
```

El script:
1. Verifica que no exista ningún `Administrador` activo previo.
2. Genera una **contraseña temporal aleatoria** de 16 caracteres mediante `random_bytes()` / `random_int()`.
3. Almacena únicamente su hash seguro (`password_hash`) con la marca `debe_cambiar_password = 1`.
4. Al iniciar sesión por primera vez en `login.php`, el sistema redirige obligatoriamente a `cambiar_password.php` para que el administrador defina su contraseña definitiva.

---

## Ejecución en local

### Opción A — Servidor embebido de PHP (desde la carpeta del repositorio)
```powershell
C:\xampp\php\php.exe -S localhost:8000 -t compras
```
Abra `http://localhost:8000/` en el navegador (redirigirá automáticamente a `login.php` si no ha iniciado sesión).

### Opción B — Apache de XAMPP
Copie `compras` a `C:\xampp\htdocs\compras`, inicie Apache y MySQL en XAMPP Control Panel y acceda a `http://localhost/compras/`.

---

## Módulos principales

- **Empleados y Departamentos:** gestión de personal y áreas solicitantes (validación de cédula de 11 dígitos, búsqueda por departamento y preservación de departamentos inactivos al editar).
- **Artículos:** catálogo con código único, unidad de medida, marca opcional y control de existencia entera `>= 0`.
- **Proveedores:** registro con RNC de 9 u 11 dígitos y datos de contacto opcionales.
- **Solicitudes de artículos:** solicitudes multi-artículo con flujo `Pendiente` → `Aprobada` / `Rechazada` (las procesadas quedan bloqueadas para edición/eliminación).
- **Órdenes de compra y recepciones:** creación directa o desde solicitudes aprobadas, cálculo automático de subtotales y totales, recepciones parciales o completas dentro de transacciones SQL (`FOR UPDATE`), bloqueo contra doble procesamiento (`idempotency_key`) y actualización exacta del inventario únicamente al recibir mercancía.
- **Consultas avanzadas y Reportes:** filtros combinados por fecha, entidad y estado, tarjetas KPI, tablas resumen, vista imprimible (`Imprimir / PDF`) y exportación CSV (UTF-8 con BOM).
- **Gestión de usuarios y registro público:** administración de cuentas, roles, vinculación con empleados, cambio obligatorio de contraseña, registro público (`registro.php`), verificación de correo mediante enlace único (`verificar_correo.php`) y reenvío (`reenviar_verificacion.php`).

---

## Roles y permisos

| Operación / Módulo | Administrador | Compras | Consulta |
| :--- | :---: | :---: | :---: |
| Ver catálogos (`Empleados`, `Departamentos`, `Artículos`, `Proveedores`) | Sí | Sí | Sí |
| Modificar `Empleados` y `Departamentos` | Sí | No | No |
| Modificar `Artículos` y `Proveedores` | Sí | Sí | No |
| Ver `Solicitudes` y `Órdenes de compra` | Sí | Sí | Sí |
| Crear / editar / aprobar / cancelar / recibir en `Solicitudes` y `Órdenes` | Sí | Sí | No |
| `Consultas`, `Reportes`, Imprimir y Exportar CSV | Sí | Sí | Sí |
| Módulo `Usuarios` (`?m=usuarios`) | Sí | No | No |
| Cambiar su propia contraseña | Sí | Sí | Sí |

---

## Medidas de seguridad implementadas

- **Autenticación y contraseñas:** todas las contraseñas se almacenan con `password_hash(..., PASSWORD_DEFAULT)` y se verifican con `password_verify()`, con rehash automático si cambia el algoritmo por defecto y política mínima de complejidad.
- **Seguridad de sesiones:** cookies con `HttpOnly`, `SameSite=Lax`, `use_strict_mode=1`, `use_only_cookies=1`, `Secure` automático bajo HTTPS, regeneración de ID al iniciar sesión o cambiar contraseña y cierre automático tras 30 minutos de inactividad.
- **Protección contra fuerza bruta:** registro de intentos fallidos en la tabla `login_intentos` (independiente de la sesión PHP), con bloqueo temporal de 15 minutos tras 5 intentos fallidos por usuario o 15 por IP (`HTTP 429`).
- **Protección CSRF:** token aleatorio por sesión (`bin2hex(random_bytes(32))`) validado con `hash_equals()` en todas las operaciones `POST`, incluyendo `logout.php`, cambio de contraseña y APIs JSON (`X-CSRF-Token`).
- **Autorización en servidor:** todas las páginas, APIs (`api.php`, `api_compras.php`, `api_usuarios.php`) y descargas (`export_csv.php`) validan autenticación, estado activo del usuario en BD, verificación de correo y permisos de rol en el backend.
- **Registro público y verificación de correo:** los nuevos registros quedan inactivos (`estado = 0`, `email_verificado = 0`) con rol fijo `Consulta` hasta validar un enlace único de un solo uso con vigencia de 24 horas (almacenado solo como hash SHA-256 en `email_verificaciones`), con protección CSRF, rate limiting en `registro_intentos` y mensajes uniformes anti-enumeración.
- **Integridad administrativa:** ningún usuario puede modificar su propio rol, y el sistema impide eliminar, inactivar o degradar al último usuario `Administrador` activo.
