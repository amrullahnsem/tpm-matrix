<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Publishing the site under a folder, e.g. https://host/tpm-matrix/ (APP_URL carries the folder). */
class FolderTest extends TestCase
{
    use RefreshDatabase;

    public function createApplication()
    {
        putenv('APP_URL=https://host.test/tpm-matrix');
        $_ENV['APP_URL'] = $_SERVER['APP_URL'] = 'https://host.test/tpm-matrix';
        $app = parent::createApplication();
        putenv('APP_URL');
        unset($_ENV['APP_URL'], $_SERVER['APP_URL']);

        return $app;
    }

    public function test_redirects_and_links_carry_the_folder_when_the_proxy_removes_it(): void
    {
        $this->get('https://host.test/tasks')->assertRedirect('https://host.test/tpm-matrix/login?next=%2Ftasks');
        $this->get('https://host.test/login')->assertOk()->assertSee('action="https://host.test/tpm-matrix/login"', false);
    }

    public function test_works_when_the_proxy_keeps_the_folder(): void
    {
        $this->get('https://host.test/tpm-matrix/login')->assertOk();
        $this->get('https://host.test/tpm-matrix/tasks')->assertRedirect('https://host.test/tpm-matrix/login?next=%2Ftasks');
    }
}
