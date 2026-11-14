
<?php

use Aws\S3\S3Client;

// S3 client
$s3 = new S3Client([
    'region' => config('AWS_REGION'),
]);

$bucket = config('AWS_BUCKET');

// Save uploaded file to S3
function storage_save(array $uploadedFile, string $extension): string
{
    global $s3, $bucket;

    $storedName = bin2hex(random_bytes(16)) . '.' . $extension;

    $s3->putObject([
        'Bucket' => $bucket,
        'Key' => 'uploads/' . $storedName,
        'SourceFile' => $uploadedFile['tmp_name'],
        'ContentType' => mime_content_type($uploadedFile['tmp_name']),
    ]);

    return $storedName;
}

// Delete file from S3
function storage_delete(?string $storedName): void
{
    if ($storedName === null || $storedName === '') {
        return;
    }

    global $s3, $bucket;

    $s3->deleteObject([
        'Bucket' => $bucket,
        'Key' => 'uploads/' . basename($storedName),
    ]);
}

// Redirect browser to a presigned S3 URL
function storage_stream(
    string $storedName,
    string $mime,
    string $downloadName,
    string $disposition
): void {
    global $s3, $bucket;

    $command = $s3->getCommand('GetObject', [
        'Bucket' => $bucket,
        'Key' => 'uploads/' . basename($storedName),
        'ResponseContentType' => $mime,
        'ResponseContentDisposition' => sprintf(
            '%s; filename="%s"; filename*=UTF-8\'\'%s',
            $disposition,
            preg_replace('/[^A-Za-z0-9._ -]/', '_', $downloadName),
            rawurlencode($downloadName)
        ),
    ]);

    $request = $s3->createPresignedRequest(
        $command,
        '+5 minutes'
    );

    header('Location: ' . (string) $request->getUri(), true, 302);
    exit();
}
