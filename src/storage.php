<?php
// Uploaded files live in an S3 bucket. The client is created lazily, so pages
// that do not touch files still work when AWS_* is not configured (e.g. locally).

use Aws\S3\S3Client;

function s3_client(): S3Client
{
    static $client = null;

    if ($client === null) {
        $client = new S3Client([
            'version' => 'latest',
            'region' => (string) config('AWS_REGION', 'eu-central-1'),
        ]);
    }

    return $client;
}

function s3_bucket(): string
{
    $bucket = (string) config('AWS_BUCKET');
    if ($bucket === '') {
        abort(500, 'File storage is not configured. Set AWS_BUCKET.');
    }
    return $bucket;
}

// Save an uploaded file to S3 and return the stored name.
function storage_save(array $uploadedFile, string $extension): string
{
    $storedName = bin2hex(random_bytes(16)) . '.' . $extension;

    s3_client()->putObject([
        'Bucket' => s3_bucket(),
        'Key' => 'uploads/' . $storedName,
        'SourceFile' => $uploadedFile['tmp_name'],
        'ContentType' => mime_content_type($uploadedFile['tmp_name']) ?: 'application/octet-stream',
    ]);

    return $storedName;
}

// Delete a file from S3.
function storage_delete(?string $storedName): void
{
    if ($storedName === null || $storedName === '') {
        return;
    }

    s3_client()->deleteObject([
        'Bucket' => s3_bucket(),
        'Key' => 'uploads/' . basename($storedName),
    ]);
}

// Redirect the browser to a short-lived presigned S3 URL.
function storage_stream(
    string $storedName,
    string $mime,
    string $downloadName,
    string $disposition
): void {
    $command = s3_client()->getCommand('GetObject', [
        'Bucket' => s3_bucket(),
        'Key' => 'uploads/' . basename($storedName),
        'ResponseContentType' => $mime,
        'ResponseContentDisposition' => sprintf(
            '%s; filename="%s"; filename*=UTF-8\'\'%s',
            $disposition,
            preg_replace('/[^A-Za-z0-9._ -]/', '_', $downloadName),
            rawurlencode($downloadName)
        ),
    ]);

    $request = s3_client()->createPresignedRequest($command, '+5 minutes');

    header('Location: ' . (string) $request->getUri(), true, 302);
    exit();
}
