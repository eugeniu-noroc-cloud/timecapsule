<?php
// File storage for capsule attachments.
//
// This is the only file that reads or writes uploaded files. They are kept in an
// Amazon S3 bucket (S3_BUCKET) under the "uploads/" prefix. The rest of the app only
// uses the three functions storage_save(), storage_delete() and storage_stream().
//
// No access keys are configured anywhere: on EC2 the AWS SDK automatically gets
// temporary credentials of the server role (timecapsule-dev-app-role) from the
// instance metadata service.

use Aws\S3\S3Client;

const STORAGE_PREFIX = 'uploads/';
const STORAGE_URL_TTL = '+5 minutes';

// One S3 client per request, created on first use.
function s3_client(): S3Client
{
    static $client = null;
    if ($client === null) {
        $client = new S3Client([
            'region' => config('AWS_REGION', 'eu-north-1'),
        ]);
    }
    return $client;
}

function s3_bucket(): string
{
    $bucket = config('S3_BUCKET');
    if ($bucket === null) {
        throw new RuntimeException('S3_BUCKET is not set in .env');
    }
    return $bucket;
}

// Object key for a stored file name, e.g. "uploads/3f9a...e1.png".
// basename() makes sure a stored name can never point outside the uploads/ prefix.
function storage_key(string $storedName): string
{
    return STORAGE_PREFIX . basename($storedName);
}

// Save an uploaded file ($_FILES['...'] entry) and return its stored name, e.g. "3f9a...e1.png".
// The name is random, so users cannot guess other people's file names.
function storage_save(array $uploadedFile, string $extension): string
{
    $storedName = bin2hex(random_bytes(16)) . '.' . $extension;
    $mime = mime_content_type($uploadedFile['tmp_name']) ?: 'application/octet-stream';

    s3_client()->putObject([
        'Bucket'      => s3_bucket(),
        'Key'         => storage_key($storedName),
        'SourceFile'  => $uploadedFile['tmp_name'],
        'ContentType' => $mime,
    ]);

    return $storedName;
}

// Delete a stored file. With versioning enabled S3 only adds a delete marker,
// so the old version stays in the bucket until the lifecycle rule removes it.
function storage_delete(?string $storedName): void
{
    if ($storedName === null || $storedName === '') {
        return;
    }

    s3_client()->deleteObject([
        'Bucket' => s3_bucket(),
        'Key'    => storage_key($storedName),
    ]);
}

// Send a stored file to the browser: redirect (302) to a presigned S3 URL valid for 5 minutes.
// The browser downloads the file directly from S3, not through this server.
// $disposition: "inline" (show in the browser) or "attachment" (download).
// Access rights of the app user are checked by the caller before this function is called.
function storage_stream(string $storedName, string $mime, string $downloadName, string $disposition): void
{
    // Keep only safe characters for the plain filename; the UTF-8 name goes in filename*.
    $asciiName = preg_replace('/[^A-Za-z0-9._ -]/', '_', $downloadName);
    $contentDisposition = sprintf(
        '%s; filename="%s"; filename*=UTF-8\'\'%s',
        $disposition,
        $asciiName,
        rawurlencode($downloadName)
    );

    $client = s3_client();
    $command = $client->getCommand('GetObject', [
        'Bucket'                     => s3_bucket(),
        'Key'                        => storage_key($storedName),
        'ResponseContentType'        => $mime,
        'ResponseContentDisposition' => $contentDisposition,
    ]);
    $url = (string) $client->createPresignedRequest($command, STORAGE_URL_TTL)->getUri();

    header('Cache-Control: no-store');
    header('Location: ' . $url, true, 302);
    exit;
}
