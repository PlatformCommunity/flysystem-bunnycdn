<?php

namespace PlatformCommunity\Flysystem\BunnyCDN\Tests;

use League\Flysystem\Config;
use League\Flysystem\UnableToGenerateTemporaryUrl;
use PHPUnit\Framework\TestCase;
use PlatformCommunity\Flysystem\BunnyCDN\BunnyCDNAdapter;
use PlatformCommunity\Flysystem\BunnyCDN\BunnyCDNClient;

class TokenAuthTest extends TestCase
{
    private const EXPIRES = 1700000600;

    private function adapter(string $root = ''): BunnyCDNAdapter
    {
        return (new BunnyCDNAdapter(new BunnyCDNClient('test', 'test'), 'https://pz-url.co.uk', $root))
            ->setTokenAuthKey('test-auth-key');
    }

    private function hs256Adapter(string $root = ''): BunnyCDNAdapter
    {
        return (new BunnyCDNAdapter(new BunnyCDNClient('test', 'test'), 'https://pz-url.co.uk/', $root))
            ->setTokenAuthKey('test-key')
            ->setTokenAuthScheme(BunnyCDNAdapter::TOKEN_AUTH_SCHEME_HS256);
    }

    private function hs256Url(string $path, array $options = [], int $expires = self::EXPIRES, string $root = ''): string
    {
        return $this->hs256Adapter($root)->temporaryUrl($path, $this->expiresAt($expires), new Config($options));
    }

    private function expiresAt(int $timestamp = self::EXPIRES): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@'.$timestamp);
    }

    /**
     * Captured from v3.4.1 before HS256 was added - the default scheme must not change.
     */
    public function test_legacy_scheme_output_is_unchanged(): void
    {
        $adapter = $this->adapter();

        $this->assertSame(
            'https://pz-url.co.uk/derivatives/42/small-abc.jpg?token=-IgVa4MnOpV6GPvCz66pCFEotH6gOjPb2bppwfZamXY&expires=1700000600',
            $adapter->temporaryUrl('derivatives/42/small-abc.jpg', $this->expiresAt(), new Config)
        );

        $this->assertSame(
            'https://pz-url.co.uk/dir/a b.jpg?width=100&token=NvT49YEjGT_jOI1LpkpFF-y2xa__IQwLwp3NPBqFqaQ&expires=1700000600&download=1&height=50&width=100',
            $adapter->temporaryUrl('/dir/a b.jpg?width=100', $this->expiresAt(), new Config([
                'withQueryParams' => ['height' => '50', 'download' => '1'],
            ]))
        );

        $this->assertSame(
            'https://pz-url.co.uk/assets/testing.txt?token=qqlNKP2nxkTYN_fjmxQGH55DQYxEFHp7TBrLxglMjsQ&expires=1700000600',
            $this->adapter('assets')->temporaryUrl('testing.txt', $this->expiresAt(), new Config)
        );

        $this->assertSame(
            'https://pz-url.co.uk/testing.txt?token=mlpAxkNa-b1MlB99xbbNEefiH8sraB5MO5HvODwBePY&expires=1700000600&a=1&b=2',
            $adapter->getTemporaryUrl('testing.txt', $this->expiresAt(), ['b' => '2', 'a' => '1'])
        );
    }

    /*
     * HS256 vectors were computed independently with Python hmac/hashlib, following Bunny's
     * reference signer (github.com/BunnyWay/BunnyCDN.TokenAuthentication): the IP is signed as
     * packed bytes with IPv6 masked to its /64. Bunny publishes no worked example with a real key.
     */
    public function test_hs256_token_matches_the_documented_formula(): void
    {
        $this->assertSame(
            'https://pz-url.co.uk/derivatives/42/small-abc.jpg?token=HS256-nfYZnj0XstJKrVXb0WYa4sujmjoQ-qXmDQUPRP3O6kU&expires=1700000600',
            $this->hs256Url('derivatives/42/small-abc.jpg')
        );
    }

    public function test_hs256_signs_the_expiry(): void
    {
        $url = $this->hs256Url('derivatives/42/small-abc.jpg', [], self::EXPIRES + 1);

        $this->assertStringEndsWith('&expires=1700000601', $url);
        $this->assertStringNotContainsString('nfYZnj0XstJKrVXb0WYa4sujmjoQ-qXmDQUPRP3O6kU', $url);
    }

    public function test_hs256_ip_lock_is_signed_but_not_added_to_the_url(): void
    {
        $this->assertSame(
            'https://pz-url.co.uk/derivatives/42/small-abc.jpg?token=HS256-1-rpur1GZayfxAegm7LgillH_W1_LA7gBHGsnq1I4DmwE&expires=1700000600',
            $this->hs256Url('derivatives/42/small-abc.jpg', ['userIp' => '203.0.113.7'])
        );
    }

    public function test_hs256_signing_an_ipv4_network_address_locks_to_the_24(): void
    {
        $this->assertStringContainsString(
            'token=HS256-1-_y4xoSxZ_1umoHnHz1QdNbHPon_iGDqm4lwYvCHg0uE&',
            $this->hs256Url('derivatives/42/small-abc.jpg', ['userIp' => '203.0.113.0'])
        );
    }

    public function test_hs256_masks_ipv6_to_its_64(): void
    {
        $token = 'token=HS256-1-KFI-SJreYB9X9LZJAYdg4LhEJa2y0iNszB4DdAWkn2Q&';

        $this->assertStringContainsString($token, $this->hs256Url('derivatives/42/small-abc.jpg', ['userIp' => '2001:db8:1:2:aaaa:bbbb:cccc:dddd']));
        $this->assertStringContainsString($token, $this->hs256Url('derivatives/42/small-abc.jpg', ['userIp' => '2001:db8:1:2::1']));
    }

    public function test_hs256_rejects_an_invalid_ip(): void
    {
        $this->expectException(UnableToGenerateTemporaryUrl::class);
        $this->expectExceptionMessage('Invalid userIp');

        $this->hs256Url('derivatives/42/small-abc.jpg', ['userIp' => '203.0.113.0/24']);
    }

    public function test_hs256_token_path_is_the_signature_path_and_is_added_to_the_url(): void
    {
        $this->assertSame(
            'https://pz-url.co.uk/derivatives/42/small-abc.jpg?token=HS256-1-TZ3b1CGDm_7z75d93-sg6q2j19H01wNiY1fmcrf6-ZQ&expires=1700000600&token_path=%2Fderivatives%2F42%2F',
            $this->hs256Url('derivatives/42/small-abc.jpg', ['userIp' => '203.0.113.7', 'tokenPath' => '/derivatives/42/'])
        );
    }

    public function test_hs256_url_encodes_the_path_but_signs_it_raw(): void
    {
        $this->assertSame(
            'https://pz-url.co.uk/derivatives/42/a%20b%2Bc.jpg?token=HS256-y1PojG5DYHmzYNxFCvtAGzOBDXszvZ1J2rQifyqCFdY&expires=1700000600',
            $this->hs256Url('derivatives/42/a b+c.jpg')
        );
    }

    public function test_hs256_signs_sorted_query_params(): void
    {
        $this->assertSame(
            'https://pz-url.co.uk/derivatives/42/small-abc.jpg?token=HS256-5IL0sEPCY3piMJ8n4PK9q3l0f_OSNV3U3ENgTZT6ltQ&expires=1700000600&download=1&width=100',
            $this->hs256Url('derivatives/42/small-abc.jpg?width=100', ['withQueryParams' => ['download' => '1']])
        );
    }

    public function test_hs256_token_ignore_params_signs_only_token_params(): void
    {
        $this->assertSame(
            'https://pz-url.co.uk/derivatives/42/small-abc.jpg?token=HS256-E7X2P4iIBbT6QvwecmdxiajU0EvMcl8cyBahV4NEhyI&expires=1700000600&token_ignore_params=true&width=100',
            $this->hs256Url('derivatives/42/small-abc.jpg', ['tokenIgnoreParams' => true, 'withQueryParams' => ['width' => '100']])
        );
    }

    public function test_hs256_scopes_the_path_to_the_root(): void
    {
        $this->assertSame(
            $this->hs256Url('derivatives/42/small-abc.jpg'),
            $this->hs256Url('42/small-abc.jpg', [], self::EXPIRES, 'derivatives')
        );
    }

    public function test_hs256_rejects_a_full_url(): void
    {
        $this->expectException(UnableToGenerateTemporaryUrl::class);

        $this->hs256Url('https://cdn.example.org/file.txt');
    }

    public function test_hs256_options_flow_through_the_laravel_compatible_method(): void
    {
        $this->assertSame(
            $this->hs256Url('derivatives/42/small-abc.jpg', ['userIp' => '203.0.113.7', 'tokenPath' => '/derivatives/42/', 'withQueryParams' => ['width' => '100']]),
            $this->hs256Adapter()->getTemporaryUrl('derivatives/42/small-abc.jpg', $this->expiresAt(), [
                'userIp' => '203.0.113.7',
                'tokenPath' => '/derivatives/42/',
                'width' => '100',
            ])
        );
    }

    public function test_legacy_scheme_refuses_hs256_only_options(): void
    {
        $this->expectException(UnableToGenerateTemporaryUrl::class);
        $this->expectExceptionMessage('needs the hs256 token auth scheme');

        $this->adapter()->getTemporaryUrl('testing.txt', $this->expiresAt(), ['userIp' => '203.0.113.7']);
    }

    public function test_invalid_scheme_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->adapter()->setTokenAuthScheme('sha512');
    }
}
