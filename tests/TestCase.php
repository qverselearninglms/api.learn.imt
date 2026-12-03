<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        parent::setUp();

        // 2026-11-11: tests must never reach a real external system.
        // DatabaseTransactions only rolls back the portal database. A Moodle
        // account created over the web-service API is permanent, so running
        // the suite with a live MOODLE_BASE_URL/LMS_API_TOKEN in .env
        // (e.g. CrossProgramTeachingTest creating a lecturer) left "New Tutor"
        // CPT...@test.local users on the LMS.
        // Blank credentials make MoodleApiClient refuse to call out, and
        // preventStrayRequests() turns any unfaked HTTP call into an
        // exception. Tests that need Moodle set their own fake config and
        // use Http::fake().
        config(['moodle.base_url' => '', 'moodle.api_token' => '']);
        Http::preventStrayRequests();
    }
}
