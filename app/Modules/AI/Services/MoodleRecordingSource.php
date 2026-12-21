<?php

namespace App\Modules\AI\Services;

use App\Models\MoodleSync\MoodleSyncCourse;
use App\Modules\MoodleSync\Services\MoodleApiClient;
use GuzzleHttp\Client;
use RuntimeException;

/** Resolve a Moodle audio/video module ID to its configured-LMS file and download it (2026-12-08). */
final class MoodleRecordingSource
{
    public function download(int $offeringId, string $moduleId, string $destination, MoodleApiClient $moodle): void
    {
        $mapping = MoodleSyncCourse::query()->where('course_offering_id', $offeringId)->firstOrFail();
        $sections = $moodle->getCourseContents((int) $mapping->moodle_course_id, true);
        $file = null;
        foreach ($sections as $section) foreach (($section['modules'] ?? []) as $module) {
            if ((string) ($module['id'] ?? '') !== $moduleId) continue;
            foreach (($module['contents'] ?? []) as $candidate) {
                $ext = strtolower(pathinfo((string) ($candidate['filename'] ?? ''), PATHINFO_EXTENSION));
                if (in_array($ext, ['mp3', 'm4a', 'aac', 'wav', 'ogg', 'mp4', 'webm', 'mkv'], true)) { $file = $candidate; break 2; }
            }
        }
        if (!$file || empty($file['fileurl'])) throw new RuntimeException('No supported audio or video file was found in the selected Moodle module.');
        $url = (string) $file['fileurl'];
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $expectedHost = strtolower((string) parse_url((string) config('moodle.base_url'), PHP_URL_HOST));
        if ($host === '' || $expectedHost === '' || $host !== $expectedHost) throw new RuntimeException('Moodle returned a file outside the configured LMS domain.');
        $response = (new Client(['timeout' => 180, 'connect_timeout' => 15]))->get($url, [
            'query' => ['token' => config('moodle.api_token')], 'sink' => $destination,
            'progress' => static function (int $total, int $downloaded): void {
                if ($downloaded > 2 * 1024 * 1024 * 1024 || $total > 2 * 1024 * 1024 * 1024) throw new RuntimeException('The lecture recording exceeds the 2 GB limit.');
            },
        ]);
        if ($response->getBody()->getSize() > 2 * 1024 * 1024 * 1024) throw new RuntimeException('The lecture recording exceeds the 2 GB limit.');
    }
}
