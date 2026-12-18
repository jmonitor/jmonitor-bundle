<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Log;

use Jmonitor\JmonitorBundle\Log\Secrets;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SecretsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function secrets(): iterable
    {
        yield 'an address' => ['Cannot reach mysql://app:s3cret@db:3306/x', 'Cannot reach mysql://db:3306/x'];
        yield 'a parameter in camel case' => ['https://api.test/v1?apiKey=s3cret&page=2', 'https://api.test/v1?apiKey=…&page=2'];
        yield 'a parameter in one word' => ['https://api.test/v1?apikey=s3cret', 'https://api.test/v1?apikey=…'];
        yield 'a prefixed parameter' => ['client_secret=s3cret&grant=code', 'client_secret=…&grant=code'];
        yield 'an environment variable' => ['MYSQL_PWD=s3cret PGPASSWORD=s3cret mysqldump', 'MYSQL_PWD=… PGPASSWORD=… mysqldump'];
        yield 'a key of a service bus' => ['SharedAccessKeyName=root;SharedAccessKey=s3cret/x=', 'SharedAccessKeyName=root;SharedAccessKey=…'];
        yield 'JSON' => ['{"user":"app","password":"s3 \"cret","port":3306}', '{"user":"app","password":…,"port":3306}'];
        yield 'JSON with an ordinary word' => ['{"token": "s3cret", "port": 3306}', '{"token": …, "port": 3306}'];
        yield 'a JSON number' => ['{"password":1234}', '{"password":…}'];
        yield 'a PHP array' => ["['password' => 's3cret', 'host' => 'db']", "['password' => …, 'host' => 'db']"];
        yield 'a dump' => ["Array ( [password] => s3cret [host] => db )", 'Array ( [password] => … [host] => db )'];
        yield 'YAML' => ['password: s3cret, host: db', 'password: …, host: db'];
    }

    #[DataProvider('secrets')]
    public function testASecretIsDropped(string $text, string $expected): void
    {
        self::assertSame($expected, Secrets::redact($text));
        self::assertSame($expected, Secrets::redact($expected));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ordinaryTexts(): iterable
    {
        yield 'a refused account, which tells the one to grant' => ["Access denied for user 'app'@'172.22.0.1' (using password: YES)"];
        yield 'an unexpected token' => ['syntax error, unexpected token: ";"'];
        yield 'a missing key' => ['Undefined array key: "name"'];
        yield 'a duplicate key' => ["Duplicate entry '1' for key 'PRIMARY'"];
        yield 'a service that is not found' => ['You have requested a non-existent service "app.token_storage".'];
        yield 'a port, then an e-mail address' => ['Nothing answered at http://localhost:8080 after 2 s, tell ops@example.com'];
    }

    #[DataProvider('ordinaryTexts')]
    public function testAnOrdinaryTextIsLeftAlone(string $text): void
    {
        self::assertSame($text, Secrets::redact($text));
    }

    public function testACutNeverLeavesTheStartOfAPassword(): void
    {
        $text = Secrets::redact(str_repeat('a', 7980) . ' mysql://app:s3cret-s3cret-s3cret@db/x');

        self::assertStringNotContainsString('s3c', $text);
        self::assertStringEndsWith(' mysql://…', $text);
    }
}
