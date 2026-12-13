<?php

namespace Tests;

use App\Http\Middleware\InstallerGuard;
use App\Services\CompanyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        CompanyContext::clear();
        InstallerGuard::markInstalled();

        // Runtime policy from the deployed .env must not leak into the suite:
        // CI copies .env.example, which turns MFA enforcement on and would
        // redirect every privileged test user to the enrolment screen. Tests
        // that exercise MFA explicitly turn it back on via config().
        config(['security.mfa.enforce' => false]);
    }
}
