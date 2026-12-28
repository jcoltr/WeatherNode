<?php

namespace Tests\Unit\Services\River;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

class RiverDockerProfileTest extends TestCase
{
    public function test_validation_profile_keeps_app_and_scheduler_on_the_same_isolated_storage(): void
    {
        $profile = Yaml::parseFile(dirname(__DIR__, 4).'/docker-compose.river-test.yml');
        $app = $profile['services']['app'];
        $scheduler = $profile['services']['scheduler'];
        $this->assertSame($app['image'], $scheduler['image']);
        $this->assertSame($app['environment'], $scheduler['environment']);
        $this->assertSame($app['volumes'], $scheduler['volumes']);
        $this->assertSame('/var/lib/weathernode-test/database.sqlite', $app['environment']['DB_DATABASE']);
        $this->assertSame('1', $app['environment']['RIVER_SMOKE_TEST']);
        $this->assertSame('', $app['environment']['APP_KEY']);
        $this->assertSame(['127.0.0.1:8098:80'], $app['ports']);
        $this->assertSame('www-data', $scheduler['user']);
        $this->assertArrayNotHasKey('container_name', $app);
        $this->assertArrayNotHasKey('container_name', $scheduler);
        foreach ($profile['volumes'] as $definition) {
            $this->assertFalse((bool) ($definition['external'] ?? false));
            $this->assertArrayNotHasKey('name', $definition ?? []);
        }
    }
}
