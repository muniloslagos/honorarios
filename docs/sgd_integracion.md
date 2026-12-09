# Integración de certificados de Honorarios con SGD

## Configuración del servidor

Configurar en el `.env` del ambiente correspondiente, sin confirmar el token en Git:

```env
SGD_BASE_URL=https://servidor-sgd/api/integraciones/v1
SGD_API_TOKEN=token_del_ambiente
```

Usar credenciales distintas en pruebas y producción. Antes de publicar el código, ejecutar
`database/sql/migration_015_sgd_certificates.sql` en la base de datos del ambiente.

Desde la modalidad manual, el paso **Enviar al director** remite el PDF original del informe
al buzón y tipo documental autorizados en el SGD. El informe no entra al buzón de firma interno
de Honorarios. Ejecutar también `database/sql/migration_016_manual_sgd.sql`. Los adjuntos de
boleta, decreto y convenio permanecen en Honorarios.

Para la prueba exclusivamente local con ambos servidores en `localhost`, se permite:

```env
APP_ENV=local
SGD_TLS_VERIFY=false
```

En producción, dejar `APP_ENV=production` y `SGD_TLS_VERIFY=true`. La excepción se ignora
si cualquiera de los dos servidores no es local o el ambiente es producción.

## Prueba de humo

Para validar localmente el contrato completo con el simulador incluido (catálogo, `201`, reintento
`200` con el mismo ID y consulta de estado), ejecutar en PowerShell:

```text
powershell -ExecutionPolicy Bypass -File tests/run_sgd_mock.ps1
```

Con un certificado PDF sin información sensible y una combinación obtenida de `GET /catalogo`:

```text
php tests/sgd_smoke.php certificado.pdf ID_BUZON ID_TIPO_DOCUMENTO "Materia de prueba"
```

La prueba lista las combinaciones autorizadas, envía el PDF, repite el envío con la misma
referencia y bytes, verifica que ambos intentos tengan el mismo `id_documento` y consulta su estado.

La descarga del PDF firmado y los webhooks no se implementan en esta etapa porque esos servicios
aún están pendientes en el SGD.
