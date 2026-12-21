<?php

namespace App\Modules\AI\Services;

use Illuminate\Support\Facades\Process;
use RuntimeException;

/** Local Whisper adapter; no audio is sent to a third-party speech service (2026-12-08). */
final class WhisperLocalSpeechToText implements SpeechToText
{
    public function transcribe(string $audioPath, string $workDir): array
    {
        if (!config('ai.stt.enabled')) throw new RuntimeException('Speech-to-text is disabled. Configure and enable the local Whisper worker first.');
        if (config('ai.stt.driver') !== 'whisper_local') throw new RuntimeException('The configured speech-to-text driver is not supported by this adapter.');
        if (!is_dir($workDir) && !mkdir($workDir, 0770, true) && !is_dir($workDir)) throw new RuntimeException('Transcription work folder could not be created.');
        $probe = Process::timeout(30)->run(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $audioPath]);
        if (!$probe->successful() || !is_numeric(trim($probe->output()))) throw new RuntimeException('Could not read the recording duration; install ffmpeg and ffprobe.');
        $duration = (float) trim($probe->output());
        if ($duration <= 0 || $duration > 8 * 60 * 60) throw new RuntimeException('Recording duration must be between 1 second and 8 hours.');
        $segments = [];
        for ($offset = 0, $part = 0; $offset < $duration; $offset += 598, $part++) {
            $chunk = $workDir.'/audio-'.$part.'.mp3';
            $length = min(600, $duration - $offset);
            $convert = Process::timeout(180)->run([config('ai.stt.ffmpeg'), '-y', '-ss', (string) $offset, '-i', $audioPath, '-t', (string) $length, '-vn', '-ac', '1', '-ar', '16000', '-b:a', '32k', $chunk]);
            if (!$convert->successful()) throw new RuntimeException('Could not prepare an audio segment; check ffmpeg on the worker.');
            $result = Process::timeout(900)->run([config('ai.stt.binary'), $chunk, '--model', config('ai.stt.model'), '--language', config('ai.stt.language'), '--output_format', 'json', '--output_dir', $workDir]);
            if (!$result->successful()) throw new RuntimeException('Local Whisper could not transcribe an audio segment.');
            $jsonPath = $workDir.'/audio-'.$part.'.json';
            $json = is_file($jsonPath) ? json_decode((string) file_get_contents($jsonPath), true) : json_decode($result->output(), true);
            if (!is_array($json)) throw new RuntimeException('Local Whisper returned invalid JSON.');
            foreach ($json['segments'] ?? [] as $segment) {
                $start = max(0, (float) ($segment['start'] ?? 0) + $offset);
                $end = max($start, (float) ($segment['end'] ?? 0) + $offset);
                $text = trim((string) ($segment['text'] ?? ''));
                if ($text === '') continue;
                $last = array_key_last($segments);
                if ($last !== null && $start < $segments[$last]['end'] && mb_strtolower($segments[$last]['text']) === mb_strtolower($text)) continue;
                $segments[] = ['start' => $start, 'end' => $end, 'text' => $text];
            }
        }
        return $segments;
    }
}
