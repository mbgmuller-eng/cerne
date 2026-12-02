<?php

namespace Tests\Unit;

use App\Support\VapidKeys;
use Minishlink\WebPush\VAPID;
use PHPUnit\Framework\TestCase;

class VapidKeysTest extends TestCase
{
    /** @return array{publicKey: string, privateKey: string} */
    private function par(): array
    {
        try {
            return VAPID::createVapidKeys();
        } catch (\Throwable) {
            // PHP do Windows sem openssl.cnf não gera chave: é limite do ambiente, não do código.
            $this->markTestSkipped('O OpenSSL deste ambiente não gera chaves (defina OPENSSL_CONF).');
        }
    }

    public function test_par_gerado_pela_biblioteca_combina(): void
    {
        $par = $this->par();

        $this->assertTrue(VapidKeys::matches($par['publicKey'], $par['privateKey']));
    }

    public function test_chave_publica_de_outro_par_nao_combina(): void
    {
        $a = $this->par();
        $b = $this->par();

        $this->assertFalse(VapidKeys::matches($b['publicKey'], $a['privateKey']));
    }

    public function test_valor_vazio_ou_malformado_nao_combina(): void
    {
        $par = $this->par();

        $this->assertFalse(VapidKeys::matches('', $par['privateKey']));
        $this->assertFalse(VapidKeys::matches($par['publicKey'], ''));
        $this->assertFalse(VapidKeys::matches($par['publicKey'], 'curta'));
        $this->assertFalse(VapidKeys::matches('!!!', '???'));
    }
}
