<?php

namespace ESolution\BCAPayment\Tests\Feature;

use ESolution\BCAPayment\Tests\TestCase;
use Illuminate\Support\Facades\File;

class InstallCommandTest extends TestCase
{
    public function test_install_is_idempotent_and_force_overwrites(): void
    {
        $target = config_path('bca.php');
        File::delete($target);

        try {
            $this->artisan('bca:install')
                ->expectsOutputToContain('BCA_CLIENT_ID')
                ->assertSuccessful();
            $this->assertFileExists($target);

            file_put_contents($target, "<?php return ['edited' => true];\n");
            $this->artisan('bca:install')->assertSuccessful();
            $this->assertStringContainsString('edited', (string) file_get_contents($target));

            $this->artisan('bca:install', ['--force' => true])->assertSuccessful();
            $this->assertStringNotContainsString('edited', (string) file_get_contents($target));
        } finally {
            File::delete($target);
        }
    }
}
