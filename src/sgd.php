<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

final class SgdApiException extends RuntimeException
{
    public int $httpStatus;
    public bool $outcomeUnknown;
    public array $response;

    public function __construct(
        string $message,
        int $httpStatus = 0,
        bool $outcomeUnknown = false,
        array $response = []
    ) {
        parent::__construct($message);
        $this->httpStatus = $httpStatus;
        $this->outcomeUnknown = $outcomeUnknown;
        $this->response = $response;
    }
}

function sgdIsConfigured(): bool
{
    return trim((string) envValue('SGD_BASE_URL', '')) !== ''
        && trim((string) envValue('SGD_API_TOKEN', '')) !== '';
}

function sgdBaseUrl(): string
{
    $baseUrl = rtrim(trim((string) envValue('SGD_BASE_URL', '')), '/');
    if ($baseUrl === '') {
        throw new RuntimeException('SGD no está configurado. Falta SGD_BASE_URL.');
    }
    if (!str_ends_with($baseUrl, '/api/integraciones/v1')) {
        throw new RuntimeException('SGD_BASE_URL debe terminar en /api/integraciones/v1.');
    }

    return $baseUrl;
}

function sgdApiToken(): string
{
    $token = trim((string) envValue('SGD_API_TOKEN', ''));
    if ($token === '') {
        throw new RuntimeException('SGD no está configurado. Falta SGD_API_TOKEN.');
    }

    return $token;
}

function sgdVerifyTls(): bool
{
    if (strtolower((string) envValue('SGD_TLS_VERIFY', 'true')) !== 'false') return true;
    $loopback = ['localhost', '127.0.0.1', '[::1]'];
    $appHost = strtolower((string) parse_url((string) envValue('APP_URL', ''), PHP_URL_HOST));
    $sgdHost = strtolower((string) parse_url(sgdBaseUrl(), PHP_URL_HOST));
    $environment = strtolower((string) envValue('APP_ENV', 'production'));
    return !(in_array($environment, ['local','development','dev','test','testing'], true)
        && in_array($appHost, $loopback, true) && in_array($sgdHost, $loopback, true));
}

function sgdErrorMessage(int $status, array $response = []): string
{
    $apiMessage = trim((string) (
        $response['message']
        ?? $response['mensaje']
        ?? $response['error']
        ?? $response['data']['message']
        ?? ''
    ));

    $message = match ($status) {
        401 => 'La credencial del SGD es inválida o expiró. Revisa SGD_API_TOKEN.',
        403 => 'El buzón o tipo de documento no está autorizado para esta integración.',
        409 => 'La referencia ya fue utilizada con un PDF o datos diferentes. No se modificó el envío anterior.',
        422 => 'El SGD rechazó los datos del documento. Revisa el destino, tipo documental, materia y PDF.',
        default => 'El SGD respondió con un error' . ($status > 0 ? ' HTTP ' . $status : '') . '.',
    };

    return $apiMessage !== '' ? $message . ' Detalle: ' . $apiMessage : $message;
}

function sgdRequest(string $method, string $path, ?array $multipart = null): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('La extensión cURL de PHP es necesaria para conectar con el SGD.');
    }

    $url = sgdBaseUrl() . '/' . ltrim($path, '/');
    $handle = curl_init($url);
    if ($handle === false) {
        throw new RuntimeException('No fue posible iniciar la conexión con el SGD.');
    }

    $headers = [
        'Authorization: Bearer ' . sgdApiToken(),
        'Accept: application/json',
    ];
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => sgdVerifyTls(),
        CURLOPT_SSL_VERIFYHOST => sgdVerifyTls() ? 2 : 0,
    ];
    if ($multipart !== null) {
        $options[CURLOPT_POSTFIELDS] = $multipart;
    }
    curl_setopt_array($handle, $options);

    $rawBody = curl_exec($handle);
    $curlError = curl_error($handle);
    $curlErrno = curl_errno($handle);
    $httpStatus = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);

    if ($rawBody === false || $curlErrno !== 0) {
        throw new SgdApiException(
            ($curlErrno === 60 ? 'El certificado HTTPS del SGD no es válido o no es de confianza.' : 'No fue posible conectar con el SGD (cURL ' . $curlErrno . ').')
                . (strtoupper($method) === 'POST' ? ' Puedes reintentar con los mismos datos.' : ''),
            0,
            strtoupper($method) === 'POST'
        );
    }

    $decoded = json_decode((string) $rawBody, true);
    $response = is_array($decoded) ? $decoded : [];
    if ($httpStatus < 200 || $httpStatus >= 300) {
        throw new SgdApiException(sgdErrorMessage($httpStatus, $response), $httpStatus, false, $response);
    }

    return ['status' => $httpStatus, 'body' => $response];
}

function sgdCatalog(): array
{
    $response = sgdRequest('GET', 'catalogo');
    $body = $response['body'];
    $destinations = $body['destinos'] ?? $body['data']['destinos'] ?? [];
    if (!is_array($destinations)) {
        throw new SgdApiException('El catálogo del SGD no tiene el formato esperado.', (int) $response['status']);
    }

    $normalized = [];
    foreach ($destinations as $destination) {
        if (!is_array($destination)) continue;
        $mailboxId = trim((string) ($destination['id_buzon'] ?? ''));
        $mailbox = trim((string) ($destination['buzon'] ?? ''));
        $documentTypeId = trim((string) ($destination['id_tipo_documento'] ?? ''));
        $documentType = trim((string) ($destination['tipo_documento'] ?? ''));
        if ($mailboxId === '' || $mailbox === '' || $documentTypeId === '' || $documentType === '') continue;
        $normalized[] = [
            'id_buzon' => $mailboxId,
            'buzon' => $mailbox,
            'id_tipo_documento' => $documentTypeId,
            'tipo_documento' => $documentType,
        ];
    }

    return $normalized;
}

function sgdDestinationIsAuthorized(array $catalog, string $mailboxId, string $documentTypeId): bool
{
    foreach ($catalog as $destination) {
        if ((string) $destination['id_buzon'] === $mailboxId
            && (string) $destination['id_tipo_documento'] === $documentTypeId) {
            return true;
        }
    }

    return false;
}

function sgdSendPdf(string $pdfPath, string $reference, string $mailboxId, string $documentTypeId, string $matter = ''): array
{
    if (!class_exists('CURLFile')) throw new RuntimeException('La extensión cURL de PHP es necesaria para enviar archivos al SGD.');
    if (!is_file($pdfPath)) throw new RuntimeException('No se encontró la copia del PDF preparada para el SGD.');
    $size = filesize($pdfPath);
    if ($size === false || $size < 1) throw new RuntimeException('El PDF preparado para el SGD está vacío.');
    if ($size > 20 * 1024 * 1024) throw new RuntimeException('El PDF supera el máximo de 20 MiB permitido por el SGD.');
    $signature = file_get_contents($pdfPath, false, null, 0, 5);
    if ($signature !== '%PDF-') throw new RuntimeException('El archivo preparado para el SGD no es un PDF válido.');

    $multipart = [
        'archivo' => new CURLFile($pdfPath, 'application/pdf', basename($pdfPath)),
        'referencia_externa' => $reference,
        'id_buzon' => $mailboxId,
        'id_tipo_documento' => $documentTypeId,
    ];
    if ($matter !== '') $multipart['materia'] = $matter;

    $response = sgdRequest('POST', 'documentos', $multipart);
    if (!in_array((int) $response['status'], [200, 201], true)) {
        throw new SgdApiException('El SGD no confirmó el ingreso del documento.', (int) $response['status']);
    }
    $body = $response['body'];
    $documentId = trim((string) ($body['id_documento'] ?? $body['data']['id_documento'] ?? ''));
    if ($documentId === '') {
        throw new SgdApiException('El SGD confirmó la solicitud, pero no devolvió id_documento.', (int) $response['status'], true, $body);
    }

    return ['http_status' => (int) $response['status'], 'id_documento' => $documentId, 'body' => $body];
}

function sgdDocumentStatus(string $documentId): array
{
    $response = sgdRequest('GET', 'documentos/' . rawurlencode($documentId));
    $body = $response['body'];
    $data = isset($body['data']) && is_array($body['data']) ? $body['data'] : $body;
    $stage = trim((string) ($data['etapa'] ?? $data['estado'] ?? $data['stage'] ?? 'Sin etapa informada'));
    $mailboxes = $data['bandejas'] ?? [];

    return [
        'http_status' => (int) $response['status'],
        'etapa' => $stage,
        'bandejas' => is_array($mailboxes) ? $mailboxes : [],
        'body' => $body,
    ];
}
