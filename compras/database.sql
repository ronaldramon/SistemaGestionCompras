CREATE DATABASE IF NOT EXISTS compras CHARACTER SET utf8mb4;
USE compras;

CREATE TABLE departamentos (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(100) NOT NULL UNIQUE,
  estado TINYINT NOT NULL DEFAULT 1
);

CREATE TABLE empleados (
  id INT AUTO_INCREMENT PRIMARY KEY,
  cedula VARCHAR(20) NOT NULL UNIQUE,
  nombre VARCHAR(80) NOT NULL,
  apellido VARCHAR(80) NOT NULL,
  email VARCHAR(120) NULL,
  departamento_id INT NOT NULL,
  estado TINYINT NOT NULL DEFAULT 1,
  FOREIGN KEY (departamento_id) REFERENCES departamentos(id)
);

CREATE TABLE articulos (
  id INT AUTO_INCREMENT PRIMARY KEY,
  codigo VARCHAR(30) NOT NULL UNIQUE,
  nombre VARCHAR(120) NOT NULL,
  marca VARCHAR(80) NULL,
  unidad VARCHAR(20) NOT NULL,
  existencia INT NOT NULL DEFAULT 0,
  estado TINYINT NOT NULL DEFAULT 1
);

CREATE TABLE proveedores (
  id INT AUTO_INCREMENT PRIMARY KEY,
  rnc VARCHAR(15) NOT NULL UNIQUE,
  nombre VARCHAR(120) NOT NULL,
  telefono VARCHAR(20) NULL,
  email VARCHAR(120) NULL,
  estado TINYINT NOT NULL DEFAULT 1
);

INSERT INTO departamentos (nombre) VALUES ('Tecnología'),('Recursos Humanos'),('Contabilidad'),('Operaciones');
INSERT INTO articulos (codigo,nombre,marca,unidad,existencia) VALUES
('PAP-001','Resma de papel carta','Xerox','Paquete',85),
('TEC-001','Teclado USB','Logitech','Unidad',40),
('HER-001','Destornillador','Stanley','Unidad',25);

CREATE TABLE IF NOT EXISTS solicitudes (
  id INT AUTO_INCREMENT PRIMARY KEY,
  numero VARCHAR(30) NOT NULL UNIQUE,
  fecha DATE NOT NULL,
  empleado_id INT NOT NULL,
  departamento_id INT NOT NULL,
  observaciones VARCHAR(255) NULL,
  estado ENUM('Pendiente','Aprobada','Rechazada') NOT NULL DEFAULT 'Pendiente',
  creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_solicitudes_fecha (fecha),
  INDEX idx_solicitudes_estado (estado),
  FOREIGN KEY (empleado_id) REFERENCES empleados(id),
  FOREIGN KEY (departamento_id) REFERENCES departamentos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS solicitud_detalles (
  id INT AUTO_INCREMENT PRIMARY KEY,
  solicitud_id INT NOT NULL,
  articulo_id INT NOT NULL,
  cantidad INT NOT NULL,
  UNIQUE KEY uk_sol_art (solicitud_id, articulo_id),
  FOREIGN KEY (solicitud_id) REFERENCES solicitudes(id) ON DELETE CASCADE,
  FOREIGN KEY (articulo_id) REFERENCES articulos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ordenes_compra (
  id INT AUTO_INCREMENT PRIMARY KEY,
  numero VARCHAR(30) NOT NULL UNIQUE,
  fecha DATE NOT NULL,
  proveedor_id INT NOT NULL,
  solicitud_id INT NULL,
  observaciones VARCHAR(255) NULL,
  subtotal DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  estado ENUM('Borrador','Pendiente','Parcialmente recibida','Recibida','Cancelada') NOT NULL DEFAULT 'Borrador',
  creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_oc_fecha (fecha),
  INDEX idx_oc_estado (estado),
  INDEX idx_oc_solicitud (solicitud_id),
  FOREIGN KEY (proveedor_id) REFERENCES proveedores(id),
  FOREIGN KEY (solicitud_id) REFERENCES solicitudes(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS orden_detalles (
  id INT AUTO_INCREMENT PRIMARY KEY,
  orden_id INT NOT NULL,
  articulo_id INT NOT NULL,
  cantidad INT NOT NULL,
  cantidad_recibida INT NOT NULL DEFAULT 0,
  costo_unitario DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  subtotal DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  UNIQUE KEY uk_oc_art (orden_id, articulo_id),
  FOREIGN KEY (orden_id) REFERENCES ordenes_compra(id) ON DELETE CASCADE,
  FOREIGN KEY (articulo_id) REFERENCES articulos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS recepciones (
  id INT AUTO_INCREMENT PRIMARY KEY,
  orden_id INT NOT NULL,
  idempotency_key VARCHAR(64) NOT NULL UNIQUE,
  fecha DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  observaciones VARCHAR(255) NULL,
  INDEX idx_rec_orden (orden_id),
  FOREIGN KEY (orden_id) REFERENCES ordenes_compra(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS recepcion_detalles (
  id INT AUTO_INCREMENT PRIMARY KEY,
  recepcion_id INT NOT NULL,
  orden_detalle_id INT NOT NULL,
  articulo_id INT NOT NULL,
  cantidad_recibida INT NOT NULL,
  UNIQUE KEY uk_rec_det (recepcion_id, orden_detalle_id),
  FOREIGN KEY (recepcion_id) REFERENCES recepciones(id) ON DELETE CASCADE,
  FOREIGN KEY (orden_detalle_id) REFERENCES orden_detalles(id),
  FOREIGN KEY (articulo_id) REFERENCES articulos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS usuarios (
  id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(50) NOT NULL UNIQUE,
  nombre VARCHAR(120) NOT NULL,
  email VARCHAR(120) NULL UNIQUE,
  email_verificado TINYINT(1) NOT NULL DEFAULT 1,
  email_verificado_en DATETIME NULL,
  password_hash VARCHAR(255) NOT NULL,
  rol ENUM('Administrador','Compras','Consulta') NOT NULL DEFAULT 'Consulta',
  empleado_id INT NULL,
  debe_cambiar_password TINYINT(1) NOT NULL DEFAULT 0,
  estado TINYINT(1) NOT NULL DEFAULT 1,
  ultimo_acceso DATETIME NULL,
  creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_usuarios_rol (rol),
  INDEX idx_usuarios_estado (estado),
  FOREIGN KEY (empleado_id) REFERENCES empleados(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS login_intentos (
  id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(50) NOT NULL,
  ip_address VARCHAR(45) NOT NULL,
  intento_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_login_user_time (username, intento_en),
  INDEX idx_login_ip_time (ip_address, intento_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS email_verificaciones (
  id INT AUTO_INCREMENT PRIMARY KEY,
  usuario_id INT NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  expira_en DATETIME NOT NULL,
  usado_en DATETIME NULL,
  creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_ev_usuario (usuario_id),
  INDEX idx_ev_expira (expira_en),
  FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS registro_intentos (
  id INT AUTO_INCREMENT PRIMARY KEY,
  accion ENUM('registro','reenvio') NOT NULL,
  identificador VARCHAR(120) NOT NULL,
  ip_address VARCHAR(45) NOT NULL,
  intento_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_reg_ip_time (accion, ip_address, intento_en),
  INDEX idx_reg_id_time (accion, identificador, intento_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pagos_proveedores (
  id INT AUTO_INCREMENT PRIMARY KEY,
  numero VARCHAR(30) NOT NULL UNIQUE,
  orden_id INT NOT NULL,
  fecha_pago DATE NOT NULL,
  monto DECIMAL(12,2) NOT NULL,
  metodo_pago ENUM('Transferencia bancaria','Cheque','Efectivo','Tarjeta corporativa','Otro') NOT NULL,
  numero_factura VARCHAR(60) NULL,
  banco VARCHAR(80) NULL,
  referencia_pago VARCHAR(100) NULL,
  observaciones VARCHAR(255) NULL,
  estado ENUM('Registrado','Anulado') NOT NULL DEFAULT 'Registrado',
  motivo_anulacion VARCHAR(255) NULL,
  anulado_por INT NULL,
  anulado_en DATETIME NULL,
  idempotency_key VARCHAR(64) NOT NULL UNIQUE,
  registrado_por INT NULL,
  creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_pagos_orden (orden_id),
  INDEX idx_pagos_fecha (fecha_pago),
  INDEX idx_pagos_estado (estado),
  INDEX idx_pagos_metodo (metodo_pago),
  FOREIGN KEY (orden_id) REFERENCES ordenes_compra(id),
  FOREIGN KEY (registrado_por) REFERENCES usuarios(id) ON DELETE SET NULL,
  FOREIGN KEY (anulado_por) REFERENCES usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
