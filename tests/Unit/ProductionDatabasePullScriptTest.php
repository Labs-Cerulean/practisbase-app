<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ProductionDatabasePullScriptTest extends TestCase
{
    public function test_the_pull_script_checks_itself_without_a_database(): void
    {
        $script = dirname(__DIR__, 2) . '/scripts/pull-production-database.sh';
        $this->assertFileExists($script);

        exec('bash ' . escapeshellarg($script) . ' --self-test 2>&1', $output, $code);
        $text = implode("\n", $output);

        $this->assertSame(0, $code, $text);
        $this->assertSame('self-test ok', trim($text));
        $this->assertStringNotContainsString('fixture-password', $text);
        $this->assertStringNotContainsString('postgresql://', $text);
        $this->assertStringNotContainsString('postgres://', $text);
    }

    public function test_shell_tracing_is_refused_before_any_pull(): void
    {
        $script = dirname(__DIR__, 2) . '/scripts/pull-production-database.sh';

        exec('bash -x ' . escapeshellarg($script) . ' --self-test 2>&1', $output, $code);
        $text = implode("\n", $output);

        $this->assertNotSame(0, $code);
        $this->assertStringNotContainsString('fixture-password', $text);
        $this->assertStringNotContainsString('postgresql://', $text);
    }

    public function test_the_scripts_do_not_store_a_database_location_or_decrypt(): void
    {
        $root = dirname(__DIR__, 2);
        $shell = file_get_contents($root . '/scripts/pull-production-database.sh');
        $powershell = file_get_contents($root . '/scripts/pull-production-database.ps1');

        $this->assertIsString($shell);
        $this->assertIsString($powershell);
        $this->assertDoesNotMatchRegularExpression('/[a-z][a-z0-9+.-]*:\/\/[^\s\'"@]+@[^\s\'"]+/i', $shell);
        $this->assertDoesNotMatchRegularExpression('/[a-z][a-z0-9+.-]*:\/\/[^\s\'"@]+@[^\s\'"]+/i', $powershell);
        $this->assertStringContainsString('pull-production-database.sh', $powershell);

        foreach (preg_split("/\r\n|\n|\r/", $shell) as $line) {
            $trim = ltrim($line);
            if ($trim === '' || str_starts_with($trim, '#')) {
                continue;
            }
            $this->assertStringNotContainsString('psql', $line);
            $this->assertStringNotContainsString('pg_dumpall', $line);
            $this->assertStringNotContainsString('MedicalVaultCrypto', $line);
            $this->assertStringNotContainsString('artisan', $line);
            $this->assertStringNotContainsString('decrypt', $line);
            if (str_contains($line, 'pg_restore') && ! str_contains($line, 'command -v')) {
                $this->assertStringContainsString('--list', $line);
            }
        }
    }
}
