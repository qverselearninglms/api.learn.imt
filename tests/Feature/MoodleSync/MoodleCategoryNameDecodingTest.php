<?php

namespace Tests\Feature\MoodleSync;

use App\Modules\MoodleSync\Services\MoodleApiClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Found live 2026-10-09: Moodle's web service returns category names
 * HTML-escaped, and the portal showed "&amp;" where Moodle shows "&".
 */
class MoodleCategoryNameDecodingTest extends TestCase
{
    public function test_category_names_come_back_as_moodle_displays_them(): void
    {
        config(['moodle.base_url' => 'https://moodle.test', 'moodle.api_token' => 'token']);
        Http::fake(['moodle.test/*' => Http::response([
            ['id' => 1, 'name' => 'SCHOOL OF BUSINESS &amp; MANAGEMENT STUDIES', 'parent' => 0],
            ['id' => 2, 'name' => 'Arts &#39;n&#39; Crafts &lt;PT&gt; &quot;Q&quot;', 'parent' => 1],
        ])]);

        $names = array_column(app(MoodleApiClient::class)->getCategories(), 'name');

        $this->assertSame(['SCHOOL OF BUSINESS & MANAGEMENT STUDIES', "Arts 'n' Crafts <PT> \"Q\""], $names);
    }
}
