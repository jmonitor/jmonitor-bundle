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
        yield 'escaped JSON' => ['{"body":"{\"password\":\"s3 \\\\\\"cret\",\"port\":3306}"}', '{"body":"{\"password\":…,\"port\":3306}"}'];
        yield 'a dumped object' => ["User Object ( [password:protected] => s3 cret [apiKey:App\\User:private] => s3cret [token] => s3cret )", 'User Object ( [password:protected] => … [apiKey:App\User:private] => … [token] => … )'];
        yield 'a dumped object over lines' => ["(\n    [password:protected] => s3 (cret)\n    [host] => db\n)", "(\n    [password:protected] => …\n    [host] => db\n)"];
        yield 'an empty password in a dumped object' => ["(\n    [password] => \n    [host] => db\n)", "(\n    [password] => \n    [host] => db\n)"];
        yield 'a dump with types' => ["[\"password\"]=>\n  string(6) \"s3cret\"\n  [\"key\":protected]=>\n  string(6) \"s3cret\"", "[\"password\"]=>\n  string(6) …\n  [\"key\":protected]=>\n  string(6) …"];
        yield 'a parameter starting with an angle bracket' => ['redis://h?auth=>s3cret&timeout=2', 'redis://h?auth=…&timeout=2'];
        yield 'an arrow' => ["password=>'s3 cret' token=> s3cret secret => s3cret", 'password=… token=… secret => …'];
        yield 'a passphrase' => ['passphrase=s3cret', 'passphrase=…'];
        yield 'a password starting with no' => ['password: no-s3cret, secret: yes!s3cret', 'password: …, secret: …'];
        yield 'an at sign and a space in an address' => ['Cannot reach mysql://app:p@s3 cret@db:3306/x', 'Cannot reach mysql://db:3306/x'];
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
        yield 'no password' => ['The server was asked with password: NO.'];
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

    public function testAnAddressKeepsItsHostBeforeAnEmailAddress(): void
    {
        self::assertSame('mysql://db is down, tell ops@example.com', Secrets::redact('mysql://app:s3cret@db is down, tell ops@example.com'));
        self::assertSame('mysql://db then redis://cache:6379', Secrets::redact('mysql://app:s3cret@db then redis://u:s3cret@cache:6379'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function heavyTexts(): iterable
    {
        foreach (['password', 'a_', '"', 'key="', "password=>'", 'http://a:', 'http://a:@', 'http://a:@ b ', "'key' ", '[key:', '\\"key\\":\\"', '@ ', 'password : '] as $pattern) {
            yield $pattern => [str_repeat($pattern, intdiv(20_000, \strlen($pattern)))];
        }
    }

    #[DataProvider('heavyTexts')]
    public function testALongTextIsReadInTime(string $text): void
    {
        $started = hrtime(true);

        self::assertNotSame(Secrets::UNREADABLE, Secrets::redact($text));
        self::assertLessThan(1.0, (hrtime(true) - $started) / 1e9);
    }

    public function testACutNeverLeavesTheStartOfAPassword(): void
    {
        $text = Secrets::redact(str_repeat('a', 7980) . ' mysql://app:s3cret-s3cret-s3cret@db/x');

        self::assertStringNotContainsString('s3c', $text);
        self::assertStringEndsWith(' mysql://…', $text);
    }
}
