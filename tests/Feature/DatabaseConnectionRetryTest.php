<?php

namespace Tests\Feature;

use App\Database\RetryingMariaDbConnector;
use App\Database\RetryingMySqlConnector;
use Illuminate\Database\Connectors\ConnectionFactory;
use PDO;
use PDOException;
use Tests\TestCase;

/**
 * A hospedagem recusa conexões ao banco por um instante. Conectar insiste com pausas crescentes; o que não é passageiro falha na hora, e o que
 * continua fora do ar ainda vira erro (para ser anotado).
 */
class DatabaseConnectionRetryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['cerne.database_retry.console' => ['delays_ms' => [10, 20, 30], 'budget_seconds' => 5]]);
    }

    public function test_o_cerne_conecta_pelo_conector_que_insiste(): void
    {
        $fabrica = app(ConnectionFactory::class);

        $this->assertInstanceOf(RetryingMySqlConnector::class, $fabrica->createConnector(['driver' => 'mysql']));
        $this->assertInstanceOf(RetryingMariaDbConnector::class, $fabrica->createConnector(['driver' => 'mariadb']));
    }

    public function test_recusa_passageira_e_superada_sem_erro(): void
    {
        $conector = $this->conector([
            'SQLSTATE[HY000] [2002] Operation not permitted',
            'SQLSTATE[HY000] [1203] User already has more than max_user_connections active connections',
        ]);

        $this->assertInstanceOf(PDO::class, $conector->createConnection('dsn', [], []));
        $this->assertSame(3, $conector->tentativas);
        $this->assertSame([10, 20], $conector->pausas);
    }

    public function test_banco_que_continua_fora_ainda_vira_erro_depois_das_tentativas(): void
    {
        $conector = $this->conector(array_fill(0, 10, 'SQLSTATE[HY000] [2002] Operation not permitted'));

        try {
            $conector->createConnection('dsn', [], []);
            $this->fail('deveria falhar');
        } catch (PDOException $e) {
            $this->assertStringContainsString('[2002]', $e->getMessage());
        }

        $this->assertSame(4, $conector->tentativas);
        $this->assertSame([10, 20, 30], $conector->pausas);
    }

    public function test_senha_errada_falha_na_primeira_sem_esperar(): void
    {
        $conector = $this->conector(array_fill(0, 10, 'SQLSTATE[HY000] [1045] Access denied for user'));

        try {
            $conector->createConnection('dsn', [], []);
            $this->fail('deveria falhar');
        } catch (PDOException $e) {
            $this->assertStringContainsString('[1045]', $e->getMessage());
        }

        // Só a tentativa imediata que o próprio Laravel já faz; nenhuma pausa nossa.
        $this->assertSame([2, []], [$conector->tentativas, $conector->pausas]);
    }

    public function test_sem_orcamento_de_tempo_nao_insiste(): void
    {
        config(['cerne.database_retry.console.budget_seconds' => 0]);
        $conector = $this->conector(['SQLSTATE[HY000] [2002] Operation not permitted']);

        $this->expectException(PDOException::class);

        $conector->createConnection('dsn', [], []);
    }

    /** @param  list<string>  $falhas  uma mensagem por tentativa que falha; depois delas a conexão abre */
    private function conector(array $falhas): RetryingMySqlConnector
    {
        return new class($falhas) extends RetryingMySqlConnector
        {
            public int $tentativas = 0;

            /** @var list<int> */
            public array $pausas = [];

            public function __construct(private array $falhas) {}

            protected function createPdoConnection($dsn, $username, #[\SensitiveParameter] $password, $options)
            {
                $this->tentativas++;
                $falha = array_shift($this->falhas);

                if ($falha !== null) {
                    throw new PDOException($falha);
                }

                // A conexão "aberta" é de mentira: o que se testa é a insistência.
                return \Mockery::mock(PDO::class);
            }

            protected function pause(int $milissegundos): void
            {
                $this->pausas[] = $milissegundos;
            }
        };
    }
}
