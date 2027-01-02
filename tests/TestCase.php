<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The repo keeps Inertia pages at resources/js/Pages (capital P);
        // the bundled inertia config points at resources/js/pages, which
        // breaks assertInertia's page-existence check on case-sensitive
        // filesystems.
        config(['inertia.pages.paths' => [resource_path('js/Pages')]]);
    }
}
