-- Esquema inicial de Pollo Fresco sin registros de negocio.
-- Laravel lo carga en una base nueva antes de las migraciones pendientes.
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS=0;

CREATE TABLE `auditorias_seguridad` (
  `auditoria_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `evento_uuid` char(36) NOT NULL,
  `usuario_id` bigint(20) unsigned DEFAULT NULL,
  `rol` varchar(30) DEFAULT NULL,
  `metodo` varchar(10) NOT NULL,
  `ruta` varchar(255) NOT NULL,
  `estado_http` smallint(5) unsigned NOT NULL,
  `ip` varchar(45) DEFAULT NULL,
  `agente` varchar(500) DEFAULT NULL,
  `creado_en` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`auditoria_id`),
  UNIQUE KEY `auditorias_seguridad_evento_uuid_unique` (`evento_uuid`),
  KEY `auditorias_seguridad_usuario_id_index` (`usuario_id`),
  KEY `auditorias_seguridad_ruta_index` (`ruta`),
  KEY `auditorias_seguridad_estado_http_index` (`estado_http`),
  KEY `auditorias_seguridad_ip_index` (`ip`),
  KEY `auditorias_seguridad_creado_en_index` (`creado_en`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `clientes` (
  `cliente_id` int(11) NOT NULL AUTO_INCREMENT,
  `dni` char(8) DEFAULT NULL,
  `nombres` varchar(80) NOT NULL,
  `apellidos` varchar(80) NOT NULL,
  `celular` char(9) DEFAULT NULL,
  `direccion` varchar(200) DEFAULT NULL,
  `ruc` char(11) DEFAULT NULL,
  `direccion_fiscal` varchar(200) DEFAULT NULL,
  `referencias` varchar(250) DEFAULT NULL,
  `latitud` decimal(10,7) DEFAULT NULL,
  `longitud` decimal(10,7) DEFAULT NULL,
  `foto_frontis_url` varchar(255) DEFAULT NULL,
  `ubicacion_actualizada_por` int(10) unsigned DEFAULT NULL,
  `ubicacion_actualizada_en` datetime DEFAULT NULL,
  `creado_en` datetime NOT NULL DEFAULT current_timestamp(),
  `actualizado_en` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `nombre_empresa` varchar(100) NOT NULL,
  PRIMARY KEY (`cliente_id`),
  UNIQUE KEY `dni` (`dni`),
  UNIQUE KEY `ruc` (`ruc`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `compras_lote` (
  `compra_lote_id` int(11) NOT NULL AUTO_INCREMENT,
  `usuario_id` int(11) NOT NULL,
  `proveedor_id` int(11) DEFAULT NULL,
  `codigo_comprobante` varchar(50) NOT NULL,
  `fecha_ingreso` date NOT NULL,
  `estado` enum('ABIERTO','CERRADO') NOT NULL DEFAULT 'ABIERTO',
  `creado_en` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`compra_lote_id`),
  KEY `fk_clote_usuario` (`usuario_id`),
  KEY `fk_clote_proveedor` (`proveedor_id`),
  CONSTRAINT `fk_clote_proveedor` FOREIGN KEY (`proveedor_id`) REFERENCES `proveedores` (`proveedor_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_clote_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`usuario_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `compras_lote_detalle` (
  `compra_lote_detalle_id` int(11) NOT NULL AUTO_INCREMENT,
  `compra_lote_id` int(11) NOT NULL,
  `producto_id` int(11) NOT NULL,
  `cantidad` decimal(10,2) NOT NULL,
  `presentacion_ingreso` varchar(30) DEFAULT NULL,
  `cantidad_presentacion` decimal(12,2) DEFAULT NULL,
  `factor_conversion` decimal(12,2) DEFAULT NULL,
  `costo_kilo` decimal(10,2) NOT NULL,
  `costo_total_compra` decimal(12,2) DEFAULT NULL,
  `precio_venta` decimal(10,2) NOT NULL,
  PRIMARY KEY (`compra_lote_detalle_id`),
  KEY `fk_cldet_lote` (`compra_lote_id`),
  KEY `fk_cldet_producto` (`producto_id`),
  CONSTRAINT `fk_cldet_lote` FOREIGN KEY (`compra_lote_id`) REFERENCES `compras_lote` (`compra_lote_id`),
  CONSTRAINT `fk_cldet_producto` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`producto_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `comprobante_series` (
  `serie_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `codigo_tipo_comprobante` varchar(4) NOT NULL,
  `nombre_tipo` varchar(40) NOT NULL,
  `serie` varchar(10) NOT NULL,
  `correlativo_actual` bigint(20) unsigned NOT NULL DEFAULT 0,
  `activo` tinyint(1) NOT NULL DEFAULT 1,
  `creado_en` timestamp NOT NULL DEFAULT current_timestamp(),
  `actualizado_en` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`serie_id`),
  UNIQUE KEY `series_tipo_serie_unique` (`codigo_tipo_comprobante`,`serie`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `config_parametros` (
  `parametro_id` int(11) NOT NULL AUTO_INCREMENT,
  `clave` varchar(60) NOT NULL,
  `valor` varchar(200) NOT NULL,
  `actualizado_por` int(11) NOT NULL,
  `actualizado_en` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`parametro_id`),
  UNIQUE KEY `clave` (`clave`),
  KEY `fk_param_usuario` (`actualizado_por`),
  CONSTRAINT `fk_param_usuario` FOREIGN KEY (`actualizado_por`) REFERENCES `usuarios` (`usuario_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `configuracion_empresa` (
  `configuracion_empresa_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `nombre_empresa` varchar(180) NOT NULL DEFAULT 'Nombre de la empresa',
  `logo_url` varchar(500) DEFAULT NULL,
  `creado_en` timestamp NOT NULL DEFAULT current_timestamp(),
  `actualizado_en` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`configuracion_empresa_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `configuracion_sunat` (
  `configuracion_sunat_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ambiente` varchar(20) NOT NULL DEFAULT 'beta',
  `ruc` varchar(11) NOT NULL,
  `razon_social` varchar(200) NOT NULL,
  `nombre_comercial` varchar(200) DEFAULT NULL,
  `direccion_fiscal` varchar(250) NOT NULL,
  `ubigeo` varchar(6) DEFAULT NULL,
  `departamento` varchar(100) DEFAULT NULL,
  `provincia` varchar(100) DEFAULT NULL,
  `distrito` varchar(100) DEFAULT NULL,
  `correo` varchar(150) DEFAULT NULL,
  `usuario_sol` varchar(100) DEFAULT NULL,
  `clave_sol_encriptada` text DEFAULT NULL,
  `certificado_ruta` varchar(255) DEFAULT NULL,
  `certificado_clave_encriptada` text DEFAULT NULL,
  `activo` tinyint(1) NOT NULL DEFAULT 0,
  `actualizado_por` int(11) DEFAULT NULL,
  `creado_en` timestamp NOT NULL DEFAULT current_timestamp(),
  `actualizado_en` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`configuracion_sunat_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `entregas_proveedor` (
  `entrega_id` int(11) NOT NULL AUTO_INCREMENT,
  `proveedor_id` int(11) NOT NULL,
  `usuario_id` int(11) NOT NULL,
  `fecha_hora` datetime NOT NULL,
  `cantidad_pollos` int(11) NOT NULL,
  `peso_total_kg` decimal(10,2) NOT NULL,
  `merma_kg` decimal(10,2) NOT NULL DEFAULT 0.00,
  `costo_total` decimal(10,2) NOT NULL,
  `tipo` varchar(50) NOT NULL DEFAULT 'POLLO',
  `creado_en` datetime NOT NULL DEFAULT current_timestamp(),
  `estado_pago` varchar(20) NOT NULL DEFAULT 'PENDIENTE',
  PRIMARY KEY (`entrega_id`),
  KEY `fk_entrega_proveedor` (`proveedor_id`),
  KEY `fk_entrega_usuario` (`usuario_id`),
  CONSTRAINT `fk_entrega_proveedor` FOREIGN KEY (`proveedor_id`) REFERENCES `proveedores` (`proveedor_id`),
  CONSTRAINT `fk_entrega_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`usuario_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `failed_jobs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `uuid` varchar(255) NOT NULL,
  `connection` text NOT NULL,
  `queue` text NOT NULL,
  `payload` longtext NOT NULL,
  `exception` longtext NOT NULL,
  `failed_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `failed_jobs_uuid_unique` (`uuid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `gasto_auditoria` (
  `auditoria_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `usuario_id` int(11) DEFAULT NULL,
  `accion` varchar(40) NOT NULL,
  `entidad` varchar(40) NOT NULL,
  `entidad_id` int(11) DEFAULT NULL,
  `fondo` varchar(30) DEFAULT NULL,
  `descripcion` varchar(250) NOT NULL,
  `datos_antes` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`datos_antes`)),
  `datos_despues` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`datos_despues`)),
  `creado_en` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`auditoria_id`),
  KEY `idx_auditoria_entidad` (`entidad`,`entidad_id`),
  KEY `idx_auditoria_fondo_fecha` (`fondo`,`creado_en`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `gasto_categorias` (
  `categoria_id` int(11) NOT NULL AUTO_INCREMENT,
  `nombre` varchar(60) NOT NULL,
  PRIMARY KEY (`categoria_id`),
  UNIQUE KEY `nombre` (`nombre`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `gasto_cierres_mensuales` (
  `cierre_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `usuario_id` int(11) NOT NULL,
  `periodo` varchar(7) NOT NULL,
  `fecha_desde` date NOT NULL,
  `fecha_hasta` date NOT NULL,
  `pollo_ventas` decimal(10,2) NOT NULL DEFAULT 0.00,
  `pollo_costos` decimal(10,2) NOT NULL DEFAULT 0.00,
  `pollo_ganancia` decimal(10,2) NOT NULL DEFAULT 0.00,
  `pollo_gastos` decimal(10,2) NOT NULL DEFAULT 0.00,
  `pollo_saldo` decimal(10,2) NOT NULL DEFAULT 0.00,
  `otros_ventas` decimal(10,2) NOT NULL DEFAULT 0.00,
  `otros_costos` decimal(10,2) NOT NULL DEFAULT 0.00,
  `otros_ganancia` decimal(10,2) NOT NULL DEFAULT 0.00,
  `otros_gastos` decimal(10,2) NOT NULL DEFAULT 0.00,
  `otros_saldo` decimal(10,2) NOT NULL DEFAULT 0.00,
  `observacion` varchar(250) DEFAULT NULL,
  `cerrado_en` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`cierre_id`),
  UNIQUE KEY `uq_gasto_cierre_periodo` (`periodo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `gastos` (
  `gasto_id` int(11) NOT NULL AUTO_INCREMENT,
  `usuario_id` int(11) NOT NULL,
  `categoria_id` int(11) DEFAULT NULL,
  `fondo` varchar(30) NOT NULL DEFAULT 'POLLO_GALLINA',
  `fecha` date NOT NULL,
  `descripcion` varchar(200) NOT NULL,
  `monto` decimal(10,2) NOT NULL,
  `nota` varchar(250) DEFAULT NULL,
  `estado` varchar(20) NOT NULL DEFAULT 'ACTIVO',
  `anulado_en` datetime DEFAULT NULL,
  `anulado_por` int(11) DEFAULT NULL,
  `motivo_anulacion` varchar(250) DEFAULT NULL,
  `creado_en` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`gasto_id`),
  KEY `fk_gasto_usuario` (`usuario_id`),
  KEY `fk_gasto_categoria` (`categoria_id`),
  CONSTRAINT `fk_gasto_categoria` FOREIGN KEY (`categoria_id`) REFERENCES `gasto_categorias` (`categoria_id`),
  CONSTRAINT `fk_gasto_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`usuario_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `mantenimiento_auditorias` (
  `mantenimiento_auditoria_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `usuario_id` bigint(20) unsigned DEFAULT NULL,
  `usuario` varchar(120) DEFAULT NULL,
  `accion` varchar(50) NOT NULL,
  `archivo` varchar(255) DEFAULT NULL,
  `estado` varchar(20) NOT NULL DEFAULT 'completado',
  `detalle` text DEFAULT NULL,
  `ip` varchar(45) DEFAULT NULL,
  `creado_en` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`mantenimiento_auditoria_id`),
  KEY `mantenimiento_auditorias_accion_creado_en_index` (`accion`,`creado_en`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `migrations` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `migration` varchar(255) NOT NULL,
  `batch` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `otros_productos_venta_lotes_consumos` (
  `consumo_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `venta_op_diaria_id` bigint(20) unsigned NOT NULL,
  `compra_lote_detalle_id` bigint(20) unsigned NOT NULL,
  `cantidad` decimal(12,4) NOT NULL,
  `costo_unitario` decimal(12,6) NOT NULL,
  `costo_total` decimal(12,2) NOT NULL,
  `creado_en` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`consumo_id`),
  KEY `op_consumos_venta_idx` (`venta_op_diaria_id`),
  KEY `op_consumos_lote_idx` (`compra_lote_detalle_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `otros_productos_ventas_diarias` (
  `venta_op_diaria_id` int(11) NOT NULL AUTO_INCREMENT,
  `usuario_id` int(11) NOT NULL,
  `pedido_id` bigint(20) unsigned DEFAULT NULL,
  `origen` varchar(20) DEFAULT NULL,
  `producto_id` int(11) NOT NULL,
  `compra_lote_detalle_id` int(11) DEFAULT NULL,
  `cantidad` decimal(10,2) NOT NULL,
  `presentacion_venta` varchar(30) DEFAULT NULL,
  `cantidad_presentacion` decimal(12,2) DEFAULT NULL,
  `factor_conversion` decimal(12,2) DEFAULT NULL,
  `precio` decimal(10,2) NOT NULL,
  `fecha_hora` datetime NOT NULL,
  `total` decimal(10,2) NOT NULL DEFAULT 0.00,
  `total_huevos` decimal(10,2) NOT NULL DEFAULT 0.00,
  `total_congelados` decimal(10,2) NOT NULL DEFAULT 0.00,
  `cerrado_en` datetime DEFAULT NULL,
  `creado_en` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`venta_op_diaria_id`),
  KEY `fk_opvd_usuario` (`usuario_id`),
  KEY `fk_venta_lote_detalle` (`compra_lote_detalle_id`),
  CONSTRAINT `fk_opvd_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`usuario_id`),
  CONSTRAINT `fk_venta_lote_detalle` FOREIGN KEY (`compra_lote_detalle_id`) REFERENCES `compras_lote_detalle` (`compra_lote_detalle_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `pagos_proveedor` (
  `pago_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `proveedor_id` int(11) DEFAULT NULL,
  `usuario_id` bigint(20) unsigned NOT NULL,
  `total` decimal(12,2) NOT NULL,
  `monto_transferencia` decimal(12,2) NOT NULL DEFAULT 0.00,
  `monto_efectivo` decimal(12,2) NOT NULL DEFAULT 0.00,
  `saldo` decimal(12,2) NOT NULL DEFAULT 0.00,
  `estado` varchar(20) NOT NULL DEFAULT 'PENDIENTE',
  `fecha_desde` date DEFAULT NULL,
  `fecha_hasta` date DEFAULT NULL,
  `cantidad_entregas` int(10) unsigned NOT NULL DEFAULT 0,
  `proveedor_pagado` varchar(255) DEFAULT NULL,
  `creado_en` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`pago_id`),
  KEY `idx_pagos_estado_creado` (`estado`,`creado_en`),
  KEY `fk_pagos_proveedor_proveedor` (`proveedor_id`),
  CONSTRAINT `fk_pagos_proveedor_proveedor` FOREIGN KEY (`proveedor_id`) REFERENCES `proveedores` (`proveedor_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pagos_proveedor_detalles` (
  `detalle_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `pago_id` bigint(20) unsigned NOT NULL,
  `entrega_id` int(11) NOT NULL,
  `monto_entrega` decimal(12,2) NOT NULL,
  `estado_pago_anterior` varchar(20) NOT NULL DEFAULT 'PENDIENTE',
  `estado_pago_nuevo` varchar(20) NOT NULL DEFAULT 'PAGADO',
  `creado_en` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`detalle_id`),
  UNIQUE KEY `uk_pago_entrega` (`pago_id`,`entrega_id`),
  KEY `idx_entrega_id` (`entrega_id`),
  CONSTRAINT `fk_ppd_entrega` FOREIGN KEY (`entrega_id`) REFERENCES `entregas_proveedor` (`entrega_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ppd_pago` FOREIGN KEY (`pago_id`) REFERENCES `pagos_proveedor` (`pago_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `password_reset_tokens` (
  `email` varchar(255) NOT NULL,
  `token` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pedido_detalle` (
  `pedido_detalle_id` int(11) NOT NULL AUTO_INCREMENT,
  `pedido_id` int(11) NOT NULL,
  `cantidad` decimal(10,2) NOT NULL DEFAULT 1.00,
  `precio_unitario` decimal(10,2) NOT NULL,
  `subtotal` decimal(10,2) NOT NULL,
  `descripcion` varchar(120) NOT NULL,
  `unidad` varchar(11) NOT NULL,
  PRIMARY KEY (`pedido_detalle_id`),
  KEY `fk_pdetalle_pedido` (`pedido_id`),
  CONSTRAINT `fk_pdetalle_pedido` FOREIGN KEY (`pedido_id`) REFERENCES `pedidos` (`pedido_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `pedido_estados` (
  `estado_id` int(11) NOT NULL AUTO_INCREMENT,
  `nombre` varchar(20) NOT NULL,
  PRIMARY KEY (`estado_id`),
  UNIQUE KEY `nombre` (`nombre`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `pedido_pagos` (
  `pedido_pago_id` int(11) NOT NULL AUTO_INCREMENT,
  `pedido_id` int(11) NOT NULL,
  `registrado_por` int(11) NOT NULL,
  `fecha_hora` datetime NOT NULL DEFAULT current_timestamp(),
  `estado_pago` enum('COMPLETO','PENDIENTE','PARCIAL') NOT NULL,
  `pago_parcial` decimal(10,2) DEFAULT NULL,
  `vuelto` decimal(10,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`pedido_pago_id`),
  KEY `fk_ppago_pedido` (`pedido_id`),
  KEY `fk_ppago_usuario` (`registrado_por`),
  CONSTRAINT `fk_ppago_pedido` FOREIGN KEY (`pedido_id`) REFERENCES `pedidos` (`pedido_id`),
  CONSTRAINT `fk_ppago_usuario` FOREIGN KEY (`registrado_por`) REFERENCES `usuarios` (`usuario_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `pedidos` (
  `pedido_id` int(11) NOT NULL AUTO_INCREMENT,
  `cliente_id` int(11) NOT NULL,
  `vendedor_usuario_id` int(11) NOT NULL,
  `delivery_usuario_id` int(11) DEFAULT NULL,
  `estado_id` int(11) NOT NULL,
  `tipo_pedido` varchar(20) NOT NULL DEFAULT 'DELIVERY',
  `mesa` varchar(50) DEFAULT NULL,
  `fecha_hora_creacion` datetime NOT NULL DEFAULT current_timestamp(),
  `fecha_hora_entrega` datetime DEFAULT NULL,
  `motivo_cancelacion` varchar(250) DEFAULT NULL,
  `latitud` decimal(10,7) DEFAULT NULL,
  `longitud` decimal(10,7) DEFAULT NULL,
  `foto_frontis_url` varchar(255) DEFAULT NULL,
  `total` decimal(10,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`pedido_id`),
  KEY `fk_pedido_cliente` (`cliente_id`),
  KEY `fk_pedido_vendedor` (`vendedor_usuario_id`),
  KEY `fk_pedido_delivery` (`delivery_usuario_id`),
  KEY `fk_pedido_estado` (`estado_id`),
  CONSTRAINT `fk_pedido_cliente` FOREIGN KEY (`cliente_id`) REFERENCES `clientes` (`cliente_id`),
  CONSTRAINT `fk_pedido_delivery` FOREIGN KEY (`delivery_usuario_id`) REFERENCES `usuarios` (`usuario_id`),
  CONSTRAINT `fk_pedido_estado` FOREIGN KEY (`estado_id`) REFERENCES `pedido_estados` (`estado_id`),
  CONSTRAINT `fk_pedido_vendedor` FOREIGN KEY (`vendedor_usuario_id`) REFERENCES `usuarios` (`usuario_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `personal_access_tokens` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `tokenable_type` varchar(255) NOT NULL,
  `tokenable_id` bigint(20) unsigned NOT NULL,
  `name` varchar(255) NOT NULL,
  `token` varchar(64) NOT NULL,
  `abilities` text DEFAULT NULL,
  `last_used_at` timestamp NULL DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `personal_access_tokens_token_unique` (`token`),
  KEY `personal_access_tokens_tokenable_type_tokenable_id_index` (`tokenable_type`,`tokenable_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `productos` (
  `producto_id` int(11) NOT NULL AUTO_INCREMENT,
  `nombre` varchar(80) NOT NULL,
  `activo` tinyint(1) NOT NULL DEFAULT 1,
  `grupo_venta` enum('HUEVOS','CONGELADO','OTROS') NOT NULL DEFAULT 'OTROS',
  PRIMARY KEY (`producto_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `proveedores` (
  `proveedor_id` int(11) NOT NULL AUTO_INCREMENT,
  `dni` char(8) DEFAULT NULL,
  `nombres` varchar(80) NOT NULL,
  `apellidos` varchar(80) NOT NULL,
  `ruc` char(11) DEFAULT NULL,
  `nombre_empresa` varchar(100) DEFAULT NULL,
  `direccion` varchar(200) DEFAULT NULL,
  `telefono` char(9) DEFAULT NULL,
  `creado_en` datetime NOT NULL DEFAULT current_timestamp(),
  `actualizado_en` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`proveedor_id`),
  UNIQUE KEY `dni` (`dni`),
  UNIQUE KEY `ruc` (`ruc`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `roles` (
  `rol_id` int(11) NOT NULL AUTO_INCREMENT,
  `nombre` varchar(30) NOT NULL,
  PRIMARY KEY (`rol_id`),
  UNIQUE KEY `nombre` (`nombre`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `sunat_comunicaciones_baja` (
  `comunicacion_baja_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `comprobante_venta_id` bigint(20) unsigned NOT NULL,
  `fecha_documento` date NOT NULL,
  `fecha_comunicacion` date NOT NULL,
  `correlativo` int(10) unsigned NOT NULL,
  `motivo` varchar(250) NOT NULL,
  `nombre_archivo` varchar(100) NOT NULL,
  `ticket` varchar(100) DEFAULT NULL,
  `estado` varchar(35) NOT NULL DEFAULT 'PENDIENTE',
  `respuesta_codigo` varchar(20) DEFAULT NULL,
  `respuesta_descripcion` text DEFAULT NULL,
  `xml_ruta` varchar(255) DEFAULT NULL,
  `cdr_ruta` varchar(255) DEFAULT NULL,
  `usuario_id` int(10) unsigned DEFAULT NULL,
  `enviado_en` timestamp NULL DEFAULT NULL,
  `consultado_en` timestamp NULL DEFAULT NULL,
  `creado_en` timestamp NOT NULL DEFAULT current_timestamp(),
  `actualizado_en` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`comunicacion_baja_id`),
  KEY `baja_venta_estado_idx` (`comprobante_venta_id`,`estado`),
  CONSTRAINT `fk_baja_venta` FOREIGN KEY (`comprobante_venta_id`) REFERENCES `ventas` (`comprobante_venta_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `sunat_resumen_detalles` (
  `resumen_detalle_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `resumen_id` bigint(20) unsigned NOT NULL,
  `comprobante_venta_id` bigint(20) unsigned NOT NULL,
  `estado_item` varchar(2) NOT NULL DEFAULT '1',
  `creado_en` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`resumen_detalle_id`),
  UNIQUE KEY `resumen_venta_unique` (`resumen_id`,`comprobante_venta_id`),
  KEY `fk_resumen_detalle_venta` (`comprobante_venta_id`),
  CONSTRAINT `fk_resumen_detalle_resumen` FOREIGN KEY (`resumen_id`) REFERENCES `sunat_resumenes_diarios` (`resumen_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_resumen_detalle_venta` FOREIGN KEY (`comprobante_venta_id`) REFERENCES `ventas` (`comprobante_venta_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `sunat_resumenes_diarios` (
  `resumen_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `fecha_documentos` date NOT NULL,
  `fecha_resumen` date NOT NULL,
  `correlativo` int(10) unsigned NOT NULL,
  `nombre_archivo` varchar(100) NOT NULL,
  `ticket` varchar(100) DEFAULT NULL,
  `estado` varchar(35) NOT NULL DEFAULT 'PENDIENTE',
  `respuesta_codigo` varchar(20) DEFAULT NULL,
  `respuesta_descripcion` text DEFAULT NULL,
  `xml_ruta` varchar(255) DEFAULT NULL,
  `cdr_ruta` varchar(255) DEFAULT NULL,
  `usuario_id` int(10) unsigned DEFAULT NULL,
  `enviado_en` timestamp NULL DEFAULT NULL,
  `consultado_en` timestamp NULL DEFAULT NULL,
  `creado_en` timestamp NOT NULL DEFAULT current_timestamp(),
  `actualizado_en` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`resumen_id`),
  UNIQUE KEY `resumen_fecha_correlativo_unique` (`fecha_resumen`,`correlativo`),
  KEY `resumen_fecha_estado_idx` (`fecha_documentos`,`estado`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `users` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `usuario` varchar(255) NOT NULL,
  `email` varchar(255) NOT NULL,
  `email_verified_at` timestamp NULL DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `role` varchar(255) NOT NULL DEFAULT 'cashier',
  `remember_token` varchar(100) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `users_email_unique` (`email`),
  UNIQUE KEY `users_usuario_unique` (`usuario`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `usuarios` (
  `usuario_id` int(11) NOT NULL AUTO_INCREMENT,
  `rol_id` int(11) NOT NULL,
  `roles_permitidos` text DEFAULT NULL,
  `nombres` varchar(80) NOT NULL,
  `apellidos` varchar(80) NOT NULL,
  `usuario` varchar(60) NOT NULL,
  `email` varchar(120) NOT NULL,
  `telefono` char(9) DEFAULT NULL,
  `password_hash` varchar(255) NOT NULL,
  `activo` tinyint(1) NOT NULL DEFAULT 1,
  `creado_en` datetime NOT NULL DEFAULT current_timestamp(),
  `actualizado_en` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`usuario_id`),
  UNIQUE KEY `email` (`email`),
  KEY `fk_usuarios_roles` (`rol_id`),
  CONSTRAINT `fk_usuarios_roles` FOREIGN KEY (`rol_id`) REFERENCES `roles` (`rol_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `venta_detalle` (
  `comprobante_venta_detalle_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `comprobante_venta_id` bigint(20) unsigned NOT NULL,
  `descripcion` varchar(120) NOT NULL,
  `unidad` varchar(10) NOT NULL DEFAULT 'UND',
  `codigo_unidad` varchar(5) NOT NULL DEFAULT 'NIU',
  `tipo_afectacion_igv` varchar(4) NOT NULL DEFAULT '20',
  `cantidad` decimal(12,2) NOT NULL,
  `precio_unitario` decimal(12,2) NOT NULL,
  `valor_unitario` decimal(14,6) NOT NULL DEFAULT 0.000000,
  `valor_venta` decimal(14,2) NOT NULL DEFAULT 0.00,
  `igv` decimal(14,2) NOT NULL DEFAULT 0.00,
  `total_impuestos` decimal(14,2) NOT NULL DEFAULT 0.00,
  `total_linea` decimal(12,2) NOT NULL,
  PRIMARY KEY (`comprobante_venta_detalle_id`),
  KEY `fk_vdet_venta` (`comprobante_venta_id`),
  CONSTRAINT `fk_vdet_venta` FOREIGN KEY (`comprobante_venta_id`) REFERENCES `ventas` (`comprobante_venta_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `ventas` (
  `comprobante_venta_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `usuario_id` int(11) NOT NULL,
  `pedido_id` bigint(20) unsigned DEFAULT NULL,
  `tipo_comprobante` varchar(20) NOT NULL,
  `codigo_tipo_comprobante` varchar(4) DEFAULT NULL,
  `serie` varchar(10) NOT NULL,
  `numero` varchar(20) NOT NULL,
  `estado_sunat` varchar(30) NOT NULL DEFAULT 'NO_ENVIADO',
  `respuesta_sunat_codigo` varchar(20) DEFAULT NULL,
  `respuesta_sunat_descripcion` text DEFAULT NULL,
  `xml_firmado_ruta` varchar(255) DEFAULT NULL,
  `cdr_ruta` varchar(255) DEFAULT NULL,
  `codigo_hash` varchar(120) DEFAULT NULL,
  `enviado_sunat_en` datetime DEFAULT NULL,
  `fecha_emision` date NOT NULL,
  `moneda` varchar(10) NOT NULL DEFAULT 'PEN',
  `forma_pago` varchar(40) NOT NULL DEFAULT 'Contado',
  `metodo_pago` varchar(30) NOT NULL DEFAULT 'efectivo',
  `cliente_tipo_documento` varchar(10) DEFAULT NULL,
  `cliente_documento` varchar(20) DEFAULT NULL,
  `cliente_nombre` varchar(150) DEFAULT NULL,
  `cliente_direccion` varchar(255) DEFAULT NULL,
  `subtotal` decimal(12,2) NOT NULL DEFAULT 0.00,
  `operacion_gravada` decimal(14,2) NOT NULL DEFAULT 0.00,
  `operacion_exonerada` decimal(14,2) NOT NULL DEFAULT 0.00,
  `operacion_inafecta` decimal(14,2) NOT NULL DEFAULT 0.00,
  `igv` decimal(14,2) NOT NULL DEFAULT 0.00,
  `total_impuestos` decimal(14,2) NOT NULL DEFAULT 0.00,
  `total` decimal(12,2) NOT NULL DEFAULT 0.00,
  `monto_recibido` decimal(12,2) DEFAULT NULL,
  `vuelto` decimal(12,2) NOT NULL DEFAULT 0.00,
  `referencia_serie` varchar(10) DEFAULT NULL,
  `referencia_numero` varchar(20) DEFAULT NULL,
  `referencia_motivo` varchar(255) DEFAULT NULL,
  `venta_referencia_id` bigint(20) unsigned DEFAULT NULL,
  `nota_motivo_codigo` varchar(4) DEFAULT NULL,
  `creado_en` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`comprobante_venta_id`),
  UNIQUE KEY `ventas_pedido_unique` (`pedido_id`),
  KEY `idx_ventas_serie_numero` (`serie`,`numero`),
  KEY `idx_ventas_fecha_emision` (`fecha_emision`),
  KEY `fk_venta_usuario` (`usuario_id`),
  CONSTRAINT `fk_venta_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`usuario_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `ventas_pollo_gallina_diarias` (
  `venta_pg_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `usuario_id` int(11) NOT NULL,
  `fecha` date NOT NULL,
  `venta_pollo` decimal(10,2) NOT NULL DEFAULT 0.00,
  `venta_gallina` decimal(10,2) NOT NULL DEFAULT 0.00,
  `observacion` varchar(250) DEFAULT NULL,
  `creado_en` timestamp NOT NULL DEFAULT current_timestamp(),
  `actualizado_en` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`venta_pg_id`),
  UNIQUE KEY `uq_ventas_pg_usuario_fecha` (`usuario_id`,`fecha`),
  CONSTRAINT `fk_ventas_pg_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`usuario_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS=1;

INSERT INTO migrations (migration, batch) VALUES
('2014_10_12_000000_create_users_table', 1),
('2014_10_12_100000_create_password_reset_tokens_table', 1),
('2019_08_19_000000_create_failed_jobs_table', 1),
('2019_12_14_000001_create_personal_access_tokens_table', 1),
('2024_01_01_000000_add_role_to_users_table', 1),
('2024_05_01_000001_add_usuario_to_users_table', 1),
('2026_01_15_000000_create_clientes_table', 1),
('2026_02_01_000000_add_proveedor_to_compras_lote_table', 1),
('2026_02_27_000000_add_tipo_to_entregas_proveedor_table', 1),
('2026_03_04_000000_create_comprobantes_venta_tables', 1),
('2026_03_09_000000_add_nombre_empresa_to_proveedores_table', 1),
('2026_03_09_000000_rename_comprobantes_tables_to_ventas_tables', 1),
('2026_03_10_000000_add_nombre_empresa_to_clientes_table', 1),
('2026_03_10_010000_add_estado_pago_to_entregas_proveedor_table', 1),
('2026_03_10_020000_create_pagos_proveedor_table', 1),
('2026_03_11_000001_add_proveedor_pagado_to_pagos_proveedor_table', 1),
('2026_03_18_020000_add_pedido_source_to_otros_productos_ventas_diarias_table', 1),
('2026_06_05_000000_add_tipo_pedido_and_mesa_to_pedidos_table', 1),
('2026_06_05_010000_add_delivery_location_fields_and_states', 1),
('2026_06_06_000000_add_huevo_presentations_to_otros_productos', 1),
('2026_06_07_000000_add_fondos_to_gastos_module', 1),
('2026_06_07_010000_add_trazabilidad_to_gastos', 1),
('2026_06_07_020000_create_gasto_cierres_mensuales', 1),
('2026_06_08_000000_add_costo_total_compra_to_compras_lote_detalle', 1),
('2026_06_08_010000_create_otros_productos_venta_lotes_consumos', 1),
('2026_06_11_000000_create_facturacion_electronica_base', 1),
('2026_06_11_010000_backfill_facturacion_electronica', 1),
('2026_06_12_000000_create_sunat_resumenes_and_credit_notes', 1),
('2026_06_12_010000_create_sunat_comunicaciones_baja', 1),
('2026_06_12_020000_link_pedidos_to_ventas', 1),
('2026_06_21_000000_add_roles_permitidos_to_usuarios_table', 1),
('2026_07_05_000000_create_mantenimiento_auditorias_table', 1),
('2026_07_06_000000_create_auditorias_seguridad_table', 1),
('2026_07_06_010000_add_two_factor_to_usuarios_table', 1),
('2026_07_07_000000_remove_two_factor_fields_from_usuarios_table', 1),
('2026_07_08_000000_create_configuracion_empresa_table', 1);
