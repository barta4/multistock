# Configuración de Seguridad - WMS

## 🔒 Credenciales Protegidas

Las credenciales sensibles ahora se gestionan mediante variables de entorno para mayor seguridad.

### Instalación Inicial

1. **Copiar el archivo de ejemplo:**
   ```bash
   cp .env.example .env
   ```

2. **Editar el archivo `.env` con las credenciales reales:**
   ```bash
   nano .env
   ```

3. **Configurar las variables:**
   ```
   DB_HOST=localhost
   DB_NAME=tu_base_datos
   DB_USER=tu_usuario
   DB_PASS=tu_contraseña_segura
   DB_CHARSET=utf8mb4

   GEMINI_API_KEY=tu_clave_de_gemini_aqui
   ```

### Gestión de Tokens de API

Los tokens de la API ya no se gestionan en este archivo. Ahora se pueden generar y guardar de forma segura desde el panel de **Administración -> Configuración** en la interfaz web del WMS.

### Permisos de Archivo

**IMPORTANTE:** El archivo `.env` debe tener permisos restrictivos:

```bash
chmod 600 .env
```

Esto asegura que solo el propietario pueda leer/escribir el archivo.

### Control de Versiones

El archivo `.env` está en `.gitignore` y **NUNCA debe ser subido a Git**.

Solo sube `.env.example` como plantilla.

### Verificar Configuración

Para verificar que todo funciona:

1. **Probar conexión a base de datos:**
   ```bash
   php -r "require 'config/db.php'; echo 'Conexión exitosa' . PHP_EOL;"
   ```

2. **Verificar variables de entorno:**
   ```bash
   php -r "require 'config/env.php'; echo 'DB_HOST: ' . env('DB_HOST') . PHP_EOL;"
   ```

## 🔐 Mejoras de Seguridad Implementadas

### 1. **SQL Injection Protection**
   - ✅ Whitelist de tablas y campos en `api/mcp.php`
   - ✅ Validación estricta en función `find_id()`
   - ✅ Parametrización completa de consultas

### 2. **Credenciales Protegidas**
   - ✅ Variables de entorno en archivo `.env`
   - ✅ Archivo `.env` excluido del control de versiones
   - ✅ Validación de credenciales requeridas
   - ✅ Logging de errores sin exponer detalles

### 3. **API Tokens Seguros**
   - ✅ Tokens cargados desde variables de entorno
   - ✅ Tokens cargados desde la base de datos y gestionados desde la UI.
   - ✅ Soporte para múltiples métodos de autenticación

## 🚀 Despliegue en Producción

### Apache/Nginx

Asegúrate de que el archivo `.env` NO sea accesible desde web:

**Apache (.htaccess):**
```apache
<Files .env>
    Order allow,deny
    Deny from all
</Files>
```

**Nginx:**
```nginx
location ~ /\.env {
    deny all;
    return 404;
}
```

### Permisos Recomendados

```bash
# Directorio raíz
chmod 755 /home/urufile/wms

# Archivos PHP
find . -type f -name "*.php" -exec chmod 644 {} \;

# Archivo de entorno
chmod 600 .env

# Directorio de configuración
chmod 750 config/
```

## 📋 Checklist de Seguridad

- [ ] Archivo `.env` creado y configurado
- [ ] Permisos 600 en archivo `.env`
- [ ] Archivo `.env` en `.gitignore`
- [ ] `.htaccess` o reglas Nginx configuradas
- [ ] Prueba de conexión exitosa
- [ ] Contraseñas fuertes (mínimo 16 caracteres)

## ⚠️ IMPORTANTE

- **NUNCA** subas el archivo `.env` a repositorios públicos
- **NUNCA** compartas tokens API por canales inseguros
- **SIEMPRE** usa HTTPS en producción
- **ROTA** los tokens API periódicamente
- **MONITOREA** los logs de acceso a la API

## 🆘 Soporte

Si encuentras problemas:

1. Verifica que el archivo `.env` existe y tiene los permisos correctos
2. Revisa los logs de PHP: `/var/log/php_errors.log`
3. Verifica la sintaxis del archivo `.env`
4. Asegúrate de que todas las variables estén definidas

---

**Última actualización:** 2025-10-04
**Versión de Seguridad:** 2.0
