<?php

namespace PlatformCommunity\Flysystem\BunnyCDN\Tests;

use League\Flysystem\Config;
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
}
