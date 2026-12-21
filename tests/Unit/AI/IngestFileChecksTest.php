<?php

namespace Tests\Unit\AI;

use App\Modules\AI\Jobs\IngestMoodleCourseJob;
use Tests\TestCase;
use ReflectionMethod;
use RuntimeException;

/** File-signature checks and the PHP PDF fallback used when pdftotext is not installed (2026-12-10). */
final class IngestFileChecksTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $f) @unlink($f);
        parent::tearDown();
    }

    private function file(string $bytes, string $ext): string
    {
        $path = sys_get_temp_dir().'/ingest-test-'.bin2hex(random_bytes(6)).'.'.$ext;
        file_put_contents($path, $bytes);
        return $this->files[] = $path;
    }

    private function invokeJob(string $method, ...$args): mixed
    {
        $m = new ReflectionMethod(IngestMoodleCourseJob::class, $method);
        return $m->invoke(new IngestMoodleCourseJob(1, 1), ...$args);
    }

    private function minimalPdf(string $text): string
    {
        $stream = "BT /F1 12 Tf 72 720 Td ($text) Tj ET";
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length '.strlen($stream)." >>\nstream\n$stream\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $pdf = "%PDF-1.4\n"; $offsets = [];
        foreach ($objects as $i => $body) { $offsets[] = strlen($pdf); $pdf .= ($i + 1)." 0 obj\n$body\nendobj\n"; }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $o) $pdf .= sprintf("%010d 00000 n \n", $o);
        return $pdf."trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";
    }

    public function test_pdf_text_is_read_without_pdftotext(): void
    {
        [$text, $pages] = $this->invokeJob('extractPdf', $this->file($this->minimalPdf('Photosynthesis basics'), 'pdf'));
        $this->assertStringContainsString('Photosynthesis basics', $text);
        $this->assertSame(1, $pages);
    }

    public function test_real_pdf_and_office_files_pass(): void
    {
        $this->invokeJob('assertRealFile', $this->file($this->minimalPdf('x'), 'pdf'), 'pdf');
        $this->invokeJob('assertRealFile', $this->file("PK\x03\x04rest-of-zip", 'pptx'), 'pptx');
        $this->addToAssertionCount(2);
    }

    public function test_moodle_json_error_is_reported_with_its_reason(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Moodle refused the download: Invalid token - token not found (invalidtoken)');
        $this->invokeJob('assertRealFile', $this->file('{"error":"Invalid token - token not found","errorcode":"invalidtoken"}', 'pdf'), 'pdf');
    }

    public function test_html_login_page_is_reported(): void
    {
        $this->expectExceptionMessage('Moodle sent back a web page instead of the file');
        $this->invokeJob('assertRealFile', $this->file('<!DOCTYPE html><html><body>Log in</body></html>', 'pptx'), 'pptx');
    }

    public function test_old_office_format_is_reported(): void
    {
        $this->expectExceptionMessage('old-format Office file');
        $this->invokeJob('assertRealFile', $this->file("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1rest", 'pptx'), 'pptx');
    }
}
