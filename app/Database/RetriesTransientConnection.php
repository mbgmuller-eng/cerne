<?php

namespace App\Database;

use Throwable;

/**
 * Na hospedagem compartilhada o banco recusa conexões por um instante (reinício, ou conexões demais ao mesmo tempo): "[2002] Connection refused",
 * "Operation not permitted". O Laravel tenta uma única vez, na mesma hora, e desiste; aqui há pausas crescentes entre as tentativas.
 *
 * Vale SÓ para abrir a conexão: nada foi executado ainda, então repetir não grava nada em dobro. Senha errada, banco inexistente e afins falham na
 * primeira. Se o banco continuar fora, o erro sobe como antes e é anotado.
 */
trait RetriesTransientConnection
{
    public function createConnection($dsn, array $config, array $options)
    {
        $tarefa = app()->runningInConsole() ? 'console' : 'web';
        $pausas = (array) config("cerne.database_retry.{$tarefa}.delays_ms", []);
        $limite = (float) config("cerne.database_retry.{$tarefa}.budget_seconds", 0);
        $inicio = microtime(true);

        foreach ($pausas as $pausa) {
            try {
                return parent::createConnection($dsn, $config, $options);
            } catch (Throwable $e) {
                // Uma espera de conexão que estourou o tempo já consumiu o orçamento: insistir só prenderia o processo.
                if (! self::isTransient($e) || microtime(true) - $inicio >= $limite) {
                    throw $e;
                }

                $this->pause((int) $pausa);
            }
        }

        return parent::createConnection($dsn, $config, $options);
    }

    /** Não alcançou o servidor (2002), ou ele está sem vaga para mais uma conexão (1040, 1203). */
    public static function isTransient(Throwable $e): bool
    {
        return preg_match('/\[(2002|1040|1203)\]/', $e->getMessage()) === 1;
    }

    protected function pause(int $milissegundos): void
    {
        usleep(max(0, $milissegundos) * 1000);
    }
}
