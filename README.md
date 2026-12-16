# API REST — Sistema POS Restaurante Don Rodo

Backend API REST desarrollado en **PHP 8 nativo con PDO** para el **Sistema de Gestión de Pedidos, Comandas, Incidencias y Cierre de Caja** del **Restaurante Don Rodo — Sabor Criollo & Brasas (San Juan de Miraflores, Lima)**.

## Requisitos
- **XAMPP** (Apache + PHP 8+ + MySQL / MariaDB)
- Base de datos MySQL `bd_donrodo` con las tablas: `roles`, `usuarios`, `platos`, `pedidos` e `incidencias`.
- Carpeta ubicada en `C:\xampp\htdocs\donrodo-api` (URL base local: `http://localhost/donrodo-api/api/`).

## Configuración de Base de Datos (`config/db.php`)
El archivo `config/db.php` gestiona la conexión PDO en UTF-8 (`utf8mb4`), zona horaria `America/Lima`, cabeceras CORS completas (`GET, POST, PUT, DELETE, OPTIONS`), respuesta HTTP `200` para solicitudes preflight `OPTIONS` y la validación de permisos de administrador.

Parámetros por defecto para XAMPP local:
```php
$host = 'localhost';
$db   = 'bd_donrodo';
$user = 'root';
$pass = '';
```

## Cabeceras de Autenticación
Para rutas protegidas y auditoría de acciones, el cliente envía:
- `Content-Type: application/json`
- `X-User-Id`: ID del usuario autenticado
- `X-User-Role`: Rol del usuario (`Administrador` o `Mesero`)

## Endpoints de la API REST

| Endpoint | Métodos | Descripción |
| :--- | :--- | :--- |
| `api/login.php` | `POST` | Valida `usuario` y `password` contra `usuarios` + `roles` (cuentas activas con `estado = 1`) y devuelve los datos del usuario autenticado. |
| `api/platos.php` | `GET`, `POST`, `PUT`, `DELETE` | CRUD completo de la carta de platos (`nombre_plato`, `categoria`, `precio`, `stock`, `estado`). Permite `?activos=1` en `GET`. Si un plato tiene historial en `pedidos`, `DELETE` lo desactiva (`estado = 0`). |
| `api/pedidos.php` | `GET`, `POST`, `PUT` | `GET`: lista pedidos con `JOIN` a `usuarios` y `platos`, filtrable por `?fecha=YYYY-MM-DD`, `?mes=YYYY-MM`, `?id_usuario=` y `?estado=`.<br>`POST`: registra uno o varios platos (`items`) de una mesa dentro de una transacción PDO con fecha/hora `America/Lima`, estado `'En Cocina'` y descuento de stock.<br>`PUT`: actualiza `estado_pedido` (`En Cocina`, `Pagado`, `Anulado`, `Cancelado`) de forma individual o por lote (`ids`). |
| `api/incidencias.php` | `GET`, `POST` | `GET`: lista incidencias/anulaciones con `JOIN` a `pedidos`, `platos` y `usuarios`, filtrable por `?fecha=` o `?mes=`.<br>`POST`: registra la incidencia dentro de una transacción PDO (`id_pedido`, `id_usuario`, `tipo_incidencia`, `motivo_detalle`, `monto_afectado`) y marca el pedido como `'Anulado'`. |
| `api/usuarios.php` | `GET`, `POST`, `PUT`, `DELETE` | CRUD completo de usuarios/meseros (acceso restringido exclusivamente a rol **Administrador**). |
| `api/backup.php` | `GET` | Genera y descarga un archivo `.sql` con el respaldo completo de la estructura y datos de las tablas de `bd_donrodo` (`roles`, `usuarios`, `platos`, `pedidos`, `incidencias`). |

## Estructura del Proyecto
```text
donrodo-api/
├── config/
│   └── db.php
├── api/
│   ├── backup.php
│   ├── incidencias.php
│   ├── login.php
│   ├── pedidos.php
│   ├── platos.php
│   └── usuarios.php
├── .gitignore
└── README.md
```
