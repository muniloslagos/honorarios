# Respaldo PHP para boletas

Desde la raíz de Honorarios, instala las dependencias con:

```sh
composer --working-dir=dependencies/boleta install --no-dev --no-scripts --prefer-dist --no-interaction
```

Si el servidor no tiene Composer, ejecuta el mismo comando en el entorno local y copia `dependencies/boleta/vendor/` al servidor junto con el código. No se requiere Python para este respaldo.

Primero se intenta el lector Python existente. Si devuelve datos incompletos, el lector PHP de texto rellena solo los campos faltantes. Los escaneos sin texto y los PDF cifrados que el lector PHP no puede abrir quedan disponibles para ingreso manual cuando Python no está disponible.
