<?php

namespace App\Modules\AI\Jobs;

use App\Models\MoodleSync\MoodleSyncCourse;
use App\Modules\MoodleSync\Services\MoodleApiClient;
use GuzzleHttp\Client;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Smalot\PdfParser\Parser as PdfParser;
use Throwable;
use ZipArchive;

/** Download and extract changed Moodle reading files into course-scoped chunks (2026-12-07). */
final class IngestMoodleCourseJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    public int $timeout = 900;

    public function __construct(public readonly int $courseOfferingId, public readonly int $jobRecordId) { $this->onConnection('database')->onQueue('ai'); }

    public function handle(MoodleApiClient $moodle): void
    {
        DB::table('ai_jobs')->where('id', $this->jobRecordId)->update(['status' => 'RUNNING', 'started_at' => now(), 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);
        $http = new Client(['timeout' => 60, 'connect_timeout' => 10, 'http_errors' => true]);
        try {
            $link = MoodleSyncCourse::query()->where('course_offering_id', $this->courseOfferingId)->firstOrFail();
            $contents = $moodle->getCourseContents((int) $link->moodle_course_id, true);
            $errors = [];
            foreach ($contents as $section) {
                foreach (($section['modules'] ?? []) as $module) {
                    if (!in_array($module['modname'] ?? '', ['resource', 'folder'], true)) continue;
                    foreach (($module['contents'] ?? []) as $file) {
                        try { $this->ingestFile($http, $file, $module, $section['name'] ?? null); }
                        catch (Throwable $e) { $errors[] = (string) ($file['filename'] ?? 'Unknown file').': '.$this->safeError($e->getMessage()); }
                    }
                }
            }
            if ($errors) throw new \RuntimeException(implode("\n", array_slice($errors, 0, 20)));
            DB::table('ai_jobs')->where('id', $this->jobRecordId)->update(['status' => 'DONE', 'finished_at' => now(), 'updated_at' => now()]);
        } catch (Throwable $e) {
            DB::table('ai_jobs')->where('id', $this->jobRecordId)->update(['status' => 'FAILED', 'error' => mb_substr($this->safeError($e->getMessage()), 0, 4000), 'finished_at' => now(), 'updated_at' => now()]);
            Log::warning('AI Moodle ingestion failed', ['jobId' => $this->jobRecordId, 'offeringId' => $this->courseOfferingId, 'error' => class_basename($e)]);
            throw $e;
        }
    }

    private function ingestFile(Client $http, array $file, array $module, ?string $sectionName): void
    {
        $name = (string) ($file['filename'] ?? '');
        $url = (string) ($file['fileurl'] ?? '');
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, ['pdf', 'docx', 'pptx', 'txt'], true) || $url === '') return;
        $host = parse_url($url, PHP_URL_HOST);
        $expectedHost = parse_url((string) config('moodle.base_url'), PHP_URL_HOST);
        if (!$host || !$expectedHost || strtolower($host) !== strtolower($expectedHost)) throw new \RuntimeException('Moodle supplied a file URL outside the configured LMS domain.');
        $moduleId = (string) ($module['id'] ?? sha1($url));
        $existing = DB::table('ai_documents')->where('course_offering_id', $this->courseOfferingId)->where('source', 'MOODLE')->where('moodle_module_id', $moduleId)->first();
        $tmpDir = storage_path('app/ai-tmp');
        if (!is_dir($tmpDir) && !mkdir($tmpDir, 0770, true) && !is_dir($tmpDir)) throw new \RuntimeException('AI temporary directory could not be created.');
        $path = $tmpDir.'/'.bin2hex(random_bytes(12)).'.'.$ext;
        try {
            $response = $http->get($url, [
                'query' => ['token' => config('moodle.api_token')], 'sink' => $path,
                'progress' => static function (int $downloadTotal, int $downloaded): void {
                    if ($downloaded > 32 * 1024 * 1024 || $downloadTotal > 32 * 1024 * 1024) throw new \RuntimeException('The source file exceeds the 32 MB ingestion limit.');
                },
            ]);
            if ($response->getBody()->getSize() > 32 * 1024 * 1024) throw new \RuntimeException('The source file exceeds the 32 MB ingestion limit.');
            $this->assertRealFile($path, $ext);
            $sha = hash_file('sha256', $path);
            if ($existing && $existing->sha256 === $sha && $existing->status === 'READY') {
                DB::table('ai_documents')->where('id', $existing->id)->update(['file_name' => $name, 'updated_at' => now()]);
                return;
            }
            [$text, $pages] = $this->extract($path, $ext);
            $status = mb_strlen(trim($text)) < 40 && $ext === 'pdf' ? 'NEEDS_OCR' : 'READY';
            $documentId = DB::table('ai_documents')->updateOrInsert(
                ['course_offering_id' => $this->courseOfferingId, 'source' => 'MOODLE', 'moodle_module_id' => $moduleId],
                ['file_name' => $name, 'mime' => $file['mimetype'] ?? null, 'sha256' => $sha, 'pages' => $pages, 'token_estimate' => (int) ceil(mb_strlen($text) / 4), 'text' => $text, 'status' => $status, 'error' => $status === 'NEEDS_OCR' ? 'This PDF appears to be scanned and needs OCR.' : null, 'ingested_at' => now(), 'updated_at' => now(), 'created_at' => $existing?->created_at ?? now()]
            );
            $documentId = (int) DB::table('ai_documents')->where('course_offering_id', $this->courseOfferingId)->where('source', 'MOODLE')->where('moodle_module_id', $moduleId)->value('id');
            DB::table('ai_document_chunks')->where('document_id', $documentId)->delete();
            if ($status === 'READY') $this->chunk($documentId, $text, $sectionName ?: $name);
        } catch (Throwable $e) {
            if ($existing) DB::table('ai_documents')->where('id', $existing->id)->update(['status' => 'FAILED', 'error' => mb_substr($this->safeError($e->getMessage()), 0, 1000), 'updated_at' => now()]);
            else DB::table('ai_documents')->insert(['course_offering_id' => $this->courseOfferingId, 'source' => 'MOODLE', 'moodle_module_id' => $moduleId, 'file_name' => $name, 'status' => 'FAILED', 'error' => mb_substr($this->safeError($e->getMessage()), 0, 1000), 'created_at' => now(), 'updated_at' => now()]);
            throw $e;
        } finally { if (is_file($path)) @unlink($path); }
    }

    private function extract(string $path, string $ext): array
    {
        if ($ext === 'txt') return [file_get_contents($path) ?: '', 1];
        if ($ext === 'pdf') return $this->extractPdf($path);
        if (!class_exists(ZipArchive::class)) throw new \RuntimeException('DOCX/PPTX extraction is unavailable; enable PHP ZipArchive.');
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) throw new \RuntimeException('This Office document is invalid.');
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->getNameIndex($i);
            if ($ext === 'docx' && $entry === 'word/document.xml' || $ext === 'pptx' && preg_match('#^ppt/slides/slide\d+\.xml$#', (string) $entry)) $entries[$entry] = $zip->getFromIndex($i);
        }
        $zip->close();
        ksort($entries, SORT_NATURAL);
        $text = implode("\n\n", array_map(fn ($xml) => html_entity_decode(strip_tags(str_replace(['</w:p>', '</a:p>', '<a:br/>'], ["\n", "\n", "\n"], (string) $xml)), ENT_QUOTES | ENT_XML1, 'UTF-8'), $entries));
        return [$text, max(1, count($entries))];
    }

    /**
     * Moodle answers a download it refuses (token without "Can download files",
     * missing capability, deleted file) with HTTP 200 and a JSON or HTML error,
     * which used to surface as "Could not extract text" / "Office document is
     * invalid". Check the file's signature and report Moodle's own reason (2026-12-10).
     */
    private function assertRealFile(string $path, string $ext): void
    {
        if ($ext === 'txt') return;
        $head = (string) file_get_contents($path, false, null, 0, 1024);
        $isPdf = str_contains($head, '%PDF-');
        $isZip = str_starts_with($head, "PK\x03\x04");
        if ($ext === 'pdf' ? $isPdf : $isZip) return;
        if (str_starts_with($head, "\xD0\xCF\x11\xE0")) throw new \RuntimeException('This is an old-format Office file (.doc/.ppt) renamed to .'.$ext.'; save it as .'.$ext.' in Office and upload it again.');
        $body = (string) file_get_contents($path, false, null, 0, 8192);
        $json = json_decode($body, true);
        if (is_array($json) && (isset($json['error']) || isset($json['errorcode']) || isset($json['exception']))) {
            $reason = trim(($json['error'] ?? $json['message'] ?? 'unknown error').(isset($json['errorcode']) ? ' ('.$json['errorcode'].')' : ''));
            throw new \RuntimeException('Moodle refused the download: '.mb_substr($reason, 0, 200).'. In Moodle, tick "Can download files" on the web service the portal uses.');
        }
        if (stripos($head, '<html') !== false || stripos($head, '<!doctype') !== false) {
            throw new \RuntimeException('Moodle sent back a web page instead of the file (usually a login page: the portal token cannot download files). In Moodle, tick "Can download files" on the web service the portal uses.');
        }
        throw new \RuntimeException('The downloaded file is not a real .'.$ext.' file; it may be damaged. Upload it again in Moodle.');
    }

    /** pdftotext when the server has it (faster, better layout); otherwise the bundled PHP parser, which needs no root install. */
    private function extractPdf(string $path): array
    {
        if (function_exists('proc_open')) {
            $result = Process::timeout(180)->run(['pdftotext', '-layout', $path, '-']);
            if ($result->successful()) {
                $text = $result->output();
                return [$text, max(1, substr_count($text, "\f"))];
            }
        }
        try {
            $pdf = (new PdfParser())->parseFile($path);
            $pages = array_map(fn ($page) => $page->getText(), $pdf->getPages());
        } catch (Throwable $e) {
            throw new \RuntimeException('Could not read this PDF (it may be damaged or password-protected).');
        }
        return [implode("\f", $pages), max(1, count($pages))];
    }

    private function chunk(int $documentId, string $text, string $title): void
    {
        $pages = explode("\f", $text);
        $chunks = []; $seq = 0;
        foreach ($pages as $pageIndex => $page) {
            $page = trim($page);
            if ($page === '') continue;
            $size = 6000; $overlap = 600;
            for ($start = 0, $length = mb_strlen($page); $start < $length; $start += $size - $overlap) {
                $part = trim(mb_substr($page, $start, $size));
                if ($part === '') continue;
                $chunks[] = ['document_id' => $documentId, 'seq' => $seq++, 'heading' => $title, 'page_from' => $pageIndex + 1, 'page_to' => $pageIndex + 1, 'text' => $part];
            }
        }
        foreach (array_chunk($chunks, 100) as $batch) DB::table('ai_document_chunks')->insert($batch);
    }

    private function safeError(string $message): string
    {
        return preg_replace('/([?&](?:token|wstoken|key|api_key)=)[^&\s]+/i', '$1[REDACTED]', $message) ?? 'Ingestion failed.';
    }
}
