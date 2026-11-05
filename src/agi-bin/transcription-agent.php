#!/usr/bin/php
<?php
// CLI helper: resolve who answered a call from the recording filename.
// Usage: transcription-agent.php <recording filename | uniqueid>
// Prints three lines: extension, display name, queue number. Each is blank when
// unknown. Always exits 0 so a lookup problem never blocks the upload.
// Called by transcription-upload.sh.

if ($argc < 2) {
    fwrite(STDERR, "Usage: transcription-agent.php <recording filename | uniqueid>\n");
    echo "\n\n\n";
    exit(0);
}

$agent = ['extension' => '', 'name' => '', 'queue' => ''];

try {
    require '/etc/freepbx.conf';

    $module   = \FreePBX::Blustartranscription();
    $uniqueid = $module::uniqueidFromFilename($argv[1]);

    // CDR rows are posted at channel teardown, which can trail the end of the
    // recording by a moment, so give them a couple of chances to land.
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $agent = $module->lookupAgent($uniqueid);
        if ($agent['extension'] !== '' || $agent['name'] !== '') {
            break;
        }
        sleep(1);
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'agent lookup failed: ' . $e->getMessage() . "\n");
}

echo str_replace(["\r", "\n"], ' ', $agent['extension']), "\n";
echo str_replace(["\r", "\n"], ' ', $agent['name']), "\n";
echo str_replace(["\r", "\n"], ' ', $agent['queue']), "\n";
