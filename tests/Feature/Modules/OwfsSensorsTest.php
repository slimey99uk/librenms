<?php

namespace LibreNMS\Tests\Feature\Modules;

use App\Facades\DeviceCache;
use LibreNMS\Data\Source\Snmp\RawSnmpResponse;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Interfaces\Data\WriteInterface;
use LibreNMS\Modules\Sensors;
use LibreNMS\OS;
use LibreNMS\Polling\Method\Methods\SnmpPollingMethod;
use LibreNMS\Tests\InMemoryDbTestCase;
use LibreNMS\Tests\Traits\FakesPollingMethods;
use Mockery;

final class OwfsSensorsTest extends InMemoryDbTestCase
{
    use FakesPollingMethods;

    private const string EXTEND_OID = '.1.3.6.1.4.1.8072.1.3.2.3.1.2';

    public function testLinuxDiscoversAndPollsNumericOwfsReadings(): void
    {
        $os = $this->makeOs([PollingMethodType::Snmp]);
        $device = $os->getDevice();
        $temperature = self::extendOid('owfs-rack.1-temp');
        $humidity = self::extendOid('owfs-rack.1-hum');
        $invalid = self::extendOid('owfs-invalid-temp');
        $other = self::extendOid('unrelated-temp');
        $error = '';
        $temperatureValue = '-4.5';
        $humidityValue = '0';

        $backend = Mockery::mock(SnmpBackendInterface::class);
        $backend->shouldReceive('walk')->andReturnUsing(function (string $target, string $oid) use ($temperature, $humidity, $invalid, $other, &$error, &$temperatureValue, &$humidityValue): RawSnmpResponse {
            return $oid === 'NET-SNMP-EXTEND-MIB::nsExtendOutputFull'
                ? new RawSnmpResponse("$temperature = \"$temperatureValue\"\n$humidity = \"$humidityValue\"\n$invalid = unavailable\n$other = 2", $error, $error === '' ? 0 : 1)
                : new RawSnmpResponse('', '', 0);
        });
        $backend->shouldReceive('get')->andReturnUsing(fn (string $target, array $oids): RawSnmpResponse => in_array($temperature, $oids, true)
            ? new RawSnmpResponse("$temperature = -3.5\n$humidity = 42", '', 0)
            : new RawSnmpResponse('SNMPv2-MIB::sysObjectID.0 = .1.3.6.1.1.1.1', '', 0));
        $this->app->instance(SnmpBackendInterface::class, $backend);
        $this->app->instance(SnmpPollingMethod::class, new SnmpPollingMethod($backend));

        $module = new Sensors;
        $module->discover($os);
        $sensors = $device->sensors()->where('sensor_source', 'owfs')->get()->keyBy('sensor_class');
        $this->assertCount(2, $sensors);
        $this->assertSame($temperature, $sensors['temperature']->sensor_oid);
        $this->assertSame('rack.1', $sensors['temperature']->sensor_descr);
        $this->assertEquals(-4.5, $sensors['temperature']->sensor_current);
        $this->assertSame($humidity, $sensors['humidity']->sensor_oid);
        $this->assertEquals(0, $sensors['humidity']->sensor_current);

        $store = Mockery::mock(WriteInterface::class);
        $store->shouldReceive('write')->once()->withArgs(fn ($measurement, $fields, $tags) => $fields == ['sensor' => -3.5] && $tags['class'] === 'temperature');
        $store->shouldReceive('write')->once()->withArgs(fn ($measurement, $fields, $tags) => $fields == ['sensor' => 42] && $tags['class'] === 'humidity');
        $module->poll($os, $store);

        $temperatureValue = 'unavailable';
        $humidityValue = '47';
        $attributes = DeviceCache::refresh($device->device_id)->toArray();
        $module->discover(OS::make($attributes));
        $this->assertEquals(-3.5, $sensors['temperature']->fresh()->sensor_current);
        $this->assertEquals(47, $sensors['humidity']->fresh()->sensor_current);

        $error = 'Timeout: No Response from 192.0.2.10';
        $attributes = DeviceCache::refresh($device->device_id)->toArray();
        $module->discover(OS::make($attributes));
        $this->assertCount(2, $device->sensors()->where('sensor_source', 'owfs')->get());
        $this->assertEquals(-3.5, $sensors['temperature']->fresh()->sensor_current);
    }

    private static function extendOid(string $token): string
    {
        return self::EXTEND_OID . '.' . strlen($token) . '.' . implode('.', unpack('C*', $token));
    }
}
