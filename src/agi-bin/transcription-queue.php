#!/usr/bin/php
<?php
// CLI helper: hand one recording to the BluStar transcribe connector container.
// Usage: transcription-queue.php <recording path> <agent ext> <agent name> <queue>
// Writes a job file into the connector's spool (pending/), atomically, so the
// container never sees a half-written job. The container uploads the recording
// to blob storage and sends it to the transcription server over Service Bus.
// Called by transcription-upload.sh. Exits 0 on success, 1 on failure.

const SPOOL_PENDING = '/var/spool/asterisk/blustar-transcribe/pending';

if ($argc < 2) {
    fwrite(STDERR, "Usage: transcription-queue.php <recording path> [agent ext] [agent name] [queue]\n");
    exit(1);
}

$path = $argv[1];
if (!is_file($path)) {
    fwrite(STDERR, "recording not found: {$path}\n");
    exit(1);
}

$fileName = basename($path);
$job = [
    'version'       => 1,
    'recordingPath' => $path,
    'fileName'      => $fileName,
    'agentExt'      => $argv[2] ?? '',
    'agentName'     => $argv[3] ?? '',
    'queue'         => $argv[4] ?? '',
    'sizeBytes'     => filesize($path),
    'queuedAt'      => gmdate('Y-m-d\TH:i:s\Z'),
];

if (!is_dir(SPOOL_PENDING) && !mkdir(SPOOL_PENDING, 0770, true) && !is_dir(SPOOL_PENDING)) {
    fwrite(STDERR, 'cannot create spool directory ' . SPOOL_PENDING . "\n");
    exit(1);
}

// Write to a dot-file first (the connector ignores those), then rename into place.
$final = SPOOL_PENDING . '/' . $fileName . '.json';
$tmp   = SPOOL_PENDING . '/.' . $fileName . '.json.tmp';
$json  = json_encode($job, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

if ($json === false || file_put_contents($tmp, $json . "\n") === false || !rename($tmp, $final)) {
    @unlink($tmp);
    fwrite(STDERR, "cannot write job file {$final}\n");
    exit(1);
}

exit(0);
