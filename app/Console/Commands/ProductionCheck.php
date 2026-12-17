<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Checklist de produção que se verifica sozinho.
 *
 * Uma lista num documento é lida uma vez e esquecida. Um comando roda
 * antes de cada publicação e falha alto quando algo regrediu — como um
 * APP_DEBUG=true esquecido depois de depurar um problema no servidor.
 */
class ProductionCheck extends Command
{
    protected $signature = 'cerne:check {--strict : Sai com erro se algum item falhar}';

    protected $description = 'Verifica se a instalação está pronta para uso real';

    private int $falhas = 0;

    public function handle(): int
    {
        $this->newLine();
        $this->components->info('Cerne — verificação da instalação');
        $this->newLine();

        $this->secao('Ambiente');
        $this->item('APP_ENV é production', app()->environment('production'),
            'Fora de production o app mostra detalhes internos em erros.');
        $this->item('APP_DEBUG está desligado', ! config('app.debug'),
            'Com debug ligado, um erro expõe variáveis de ambiente e trechos de código.');
        $this->item('APP_URL usa https', str_starts_with((string) config('app.url'), 'https://'),
            'Sessão e cookies seguros dependem de HTTPS.');
        $this->item('APP_KEY definida', filled(config('app.key')),
            'Sem ela a sessão e os dados criptografados não funcionam.');
        $this->item('Fuso horário do Brasil', config('app.timezone') === 'America/Sao_Paulo',
            'Vencimentos e competências dependem do fuso.');

        $this->secao('Sessão e cookies');
        $this->item('Cookie de sessão marcado como seguro', (bool) config('session.secure'),
            'Sem isso o cookie trafega em texto puro se alguém forçar http.');
        $this->item('Cookie de sessão HttpOnly', (bool) config('session.http_only'),
            'Impede que script no navegador leia o cookie.');
        $this->item('SameSite definido', in_array(config('session.same_site'), ['lax', 'strict'], true),
            'Protege contra requisições forjadas de outros sites.');
        $this->item('Sessão cifrada no banco', (bool) config('session.encrypt'),
            'Com SESSION_ENCRYPT desligado, a tabela sessions guarda o conteúdo da sessão em texto puro (quem lê o banco lê a sessão). Ligar desconecta todo mundo uma vez.', aviso: true);

        $this->secao('Segurança de acesso');
        $this->item('Segundo passo obrigatório para profissionais e administradores', (bool) config('cerne.security.two_factor_required'),
            'Com CERNE_TWO_FACTOR_REQUIRED desligado, a senha sozinha abre a conta de quem vê dado de outras pessoas. Ligar obriga cada profissional a configurar o aplicativo autenticador no próximo acesso.', aviso: true);
        $this->item('Log com nível de aviso ou acima', ! in_array(config('logging.channels.daily.level'), ['debug', 'info'], true),
            'LOG_LEVEL=debug grava muito detalhe (consultas, ids) em arquivo de texto. Use warning em produção.', aviso: true);
        $this->item('Log com rotação diária', in_array('daily', (array) config('logging.channels.stack.channels'), true),
            'LOG_STACK=single cria um arquivo único que cresce sem fim e guarda dado antigo para sempre. Use daily (LOG_DAILY_DAYS=14).', aviso: true);

        $this->secao('Banco de dados');
        $this->item('Conexão com o banco', $this->bancoResponde(),
            'O app não sobe sem banco.');
        $this->item('Migrations aplicadas', $this->migrationsEmDia(),
            'Tabela faltando derruba a primeira tela que a use.');
        $this->item('Sem contas de demonstração', $this->semContasDemo(),
            'ana@cerne.test com senha "password" em um servidor real é porta aberta.');

        $this->secao('Filas e agendador');
        $this->item('Fila usa driver de banco', config('queue.default') === 'database',
            'O driver sync travaria a requisição durante a extração de PDF.');
        $this->item('Agendador batendo', $this->agendadorRodou(),
            'Último batimento: '.$this->ultimoBatimento().'. Sem o cron, contas fixas e faturas não avançam sozinhas. Ver DEPLOY.md.');
        $this->item('Fila sem jobs presos', $this->filaSaudavel(),
            'Jobs acumulados indicam que o queue:work não está rodando.');

        $this->secao('Importação por IA');
        $this->item('ANTHROPIC_API_KEY configurada', filled(config('cerne.ai.api_key')),
            'Sem ela os PDFs ficam na fila para sempre.', aviso: true);
        $this->item('Disco de documentos gravável', $this->discoGravavel(),
            'O upload falha silenciosamente sem permissão de escrita.');
        $this->item('Documentos fora da pasta pública', ! str_contains(
            (string) config('filesystems.disks.'.config('cerne.documents.disk').'.root'),
            'public'
        ), 'Extrato bancário em pasta pública é acessível por URL.');

        $this->secao('Cobrança (Asaas)');
        $this->item('ASAAS_API_KEY configurada', filled(config('services.asaas.api_key')),
            'Sem ela ninguém consegue assinar: a criação do cliente e da assinatura na Asaas falha.', aviso: true);
        $this->item('API da Asaas é a de produção', blank(config('services.asaas.api_key')) || ! str_contains((string) config('services.asaas.base_url'), 'sandbox'),
            'A chave está preenchida mas a URL ainda é a do Sandbox: as cobranças seriam de teste, sem dinheiro real. Use https://api.asaas.com/v3.');
        $this->item('Token do webhook definido', blank(config('services.asaas.api_key')) || filled(config('services.asaas.webhook_token')),
            'Com a chave preenchida e sem token, o webhook recusa todos os avisos de pagamento e ninguém seria liberado.');

        $this->item('Bloqueio por falta de assinatura ligado', (bool) config('billing.enforce_access'),
            'Com BILLING_ENFORCE_ACCESS desligado, o acesso não trava quando o teste acaba. Revise as contas existentes e ligue.', aviso: true);

        $this->item('Emissão de nota fiscal ligada', (bool) config('billing.invoices.enabled'),
            'Com BILLING_ISSUE_INVOICES desligado, as assinaturas pagas não geram nota fiscal. Ligue depois de configurar a parte fiscal na Asaas.', aviso: true);
        $this->item('Nota fiscal com serviço e ISS definidos', ! config('billing.invoices.enabled') || \App\Services\InvoiceSettingsService::isConfigured(),
            'A emissão está ligada, mas falta BILLING_NF_SERVICE_CODE (ou _ID) ou BILLING_NF_ISS: a Asaas recusa a configuração e nenhuma nota é emitida.');

        $this->secao('Notificações');
        $this->item('Chaves VAPID válidas', $this->vapidValida(),
            'Faltam chaves ou o assunto, ou algum valor está malformado (ex.: duas linhas do .env coladas numa). A notificação push falha silenciosamente mesmo com a pessoa inscrita. Gere um par novo com php artisan webpush:vapid e confira VAPID_SUBJECT (mailto:).', aviso: true);
        $this->item('Chave VAPID pública combina com a privada', $this->vapidParCombina(),
            'A chave pública do .env não é a da chave privada: o aparelho se inscreve e todo envio é recusado ou tratado como "aparelho que não existe mais". Gere um par novo com php artisan webpush:vapid, ponha as DUAS no .env e peça a cada pessoa para ativar os avisos de novo.', aviso: true);

        $this->secao('Investimentos');
        $this->item('Cotações de USDT, BTC e ETH em dia', app(\App\Services\CurrencyRateService::class)->isFresh(),
            'Sem cotação dos últimos 3 dias, o valor em reais dos investimentos nessas moedas fica parado. Rode php artisan cerne:update-currency-rates e confira o agendador.', aviso: true);

        $this->item('Meta Selic em dia (aposentadoria)', app(\App\Services\SelicRateService::class)->isFresh(),
            'Sem a taxa dos últimos 7 dias, o valor necessário do objetivo de aposentadoria usa uma Selic antiga. Rode php artisan cerne:update-selic e confira o agendador.', aviso: true);

        $this->item('CDI e IPCA em dia (estimativa dos objetivos)', app(\App\Services\Market\MarketIndexService::class)->isFresh(),
            'Sem o CDI dos últimos 7 dias e o IPCA do último mês, investimento em CDI ou IPCA ligado a um objetivo não gera estimativa. Rode php artisan cerne:update-indexes e confira o agendador.', aviso: true);

        $this->secao('Erros');
        $this->item('Acompanhamento de erros ligado', (bool) config('cerne.error_tracking.enabled'),
            'Com ERROR_TRACKING desligado nenhum erro é anotado e o relatório diário sai vazio.');
        $this->item('Relatório diário de erros tem destinatário', app(\App\Services\ErrorTracking\ErrorDigest::class)->recipients() !== [],
            'Defina ERROR_REPORT_EMAILS ou cadastre um administrador da plataforma: sem destinatário o relatório das 08:10 não sai.', aviso: true);

        $this->secao('Privacidade (LGPD)');
        $this->item('Encarregado (DPO) com e-mail definido', filled(config('cerne.legal.dpo_email')),
            'Defina CERNE_DPO_EMAIL (e CERNE_DPO_NAME): a Política de Privacidade precisa dizer a quem o titular recorre.', aviso: true);
        $this->item('Controlador identificado', filled(config('cerne.legal.controller_name')),
            'Defina CERNE_CONTROLLER_NAME (e CERNE_CONTROLLER_CNPJ): a Política de Privacidade precisa dizer quem é o responsável pelos dados.', aviso: true);
        $this->item('Campos sensíveis cifrados no banco', \App\Console\Commands\EncryptSensitiveData::plaintextRows() === 0,
            'Há linhas com CPF/CNPJ ou dado de saúde em texto puro. Rode php artisan cerne:encrypt-sensitive (antes com --dry-run).', aviso: true);

        $this->secao('Cache');
        $this->item('Configuração em cache', file_exists(base_path('bootstrap/cache/config.php')),
            'Sem cache o Laravel lê e analisa todos os arquivos de config a cada requisição.');
        $this->item('Rotas em cache', file_exists(base_path('bootstrap/cache/routes-v7.php')),
            'Mesmo motivo — e a hospedagem compartilhada tem CPU contada.');

        $this->newLine();

        if ($this->falhas === 0) {
            $this->components->info('Tudo certo.');

            return self::SUCCESS;
        }

        $this->components->error("{$this->falhas} item(ns) precisam de atenção.");

        return $this->option('strict') ? self::FAILURE : self::SUCCESS;
    }

    // -----------------------------------------------------------------

    private function secao(string $titulo): void
    {
        $this->line("  <fg=cyan;options=bold>{$titulo}</>");
    }

    private function item(string $rotulo, bool $ok, string $porque, bool $aviso = false): void
    {
        if ($ok) {
            $this->line("    <fg=green>✓</> {$rotulo}");

            return;
        }

        if ($aviso) {
            $this->line("    <fg=yellow>!</> {$rotulo}");
            $this->line("      <fg=gray>{$porque}</>");

            return;
        }

        $this->falhas++;
        $this->line("    <fg=red>✗</> {$rotulo}");
        $this->line("      <fg=gray>{$porque}</>");
    }

    /**
     * Não basta estar preenchida: a biblioteca de push só descobre uma chave
     * malformada na hora de assinar o envio, e a falha some em silêncio. O
     * validador dela confere o assunto e o tamanho das duas chaves
     * (pública 65 bytes, privada 32 bytes, depois de decodificadas).
     */
    private function vapidValida(): bool
    {
        try {
            \Minishlink\WebPush\VAPID::validate([
                'subject' => (string) config('webpush.vapid.subject'),
                'publicKey' => (string) config('webpush.vapid.public_key'),
                'privateKey' => (string) config('webpush.vapid.private_key'),
            ]);

            return filled(config('webpush.vapid.subject'));
        } catch (\Throwable) {
            return false;
        }
    }

    private function vapidParCombina(): bool
    {
        return \App\Support\VapidKeys::matches(
            (string) config('webpush.vapid.public_key'),
            (string) config('webpush.vapid.private_key'),
        );
    }

    private function bancoResponde(): bool
    {
        try {
            DB::connection()->getPdo();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function migrationsEmDia(): bool
    {
        try {
            $aplicadas = DB::table('migrations')->count();
            $arquivos = count(glob(database_path('migrations/*.php')));

            return $aplicadas >= $arquivos;
        } catch (\Throwable) {
            return false;
        }
    }

    private function semContasDemo(): bool
    {
        try {
            return ! DB::table('users')->where('email', 'like', '%@cerne.test')->exists();
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * O batimento é carimbado a cada minuto pelo agendador (ver
     * routes/console.php). Cinco minutos de tolerância cobrem planos cujo
     * cron mínimo é de 5 em 5 minutos.
     */
    private function agendadorRodou(): bool
    {
        $batimento = \Illuminate\Support\Facades\Cache::get('cerne:scheduler:heartbeat');

        if ($batimento === null) {
            return false;
        }

        try {
            return \Carbon\CarbonImmutable::parse($batimento)->greaterThan(now()->subMinutes(6));
        } catch (\Throwable) {
            return false;
        }
    }

    /** Quando foi o último batimento — mostrado quando falha. */
    private function ultimoBatimento(): string
    {
        $batimento = \Illuminate\Support\Facades\Cache::get('cerne:scheduler:heartbeat');

        return $batimento === null
            ? 'nunca'
            : \Carbon\CarbonImmutable::parse($batimento)->diffForHumans();
    }

    private function filaSaudavel(): bool
    {
        try {
            $presos = DB::table('jobs')
                // Só o que já devia ter rodado: o aviso de rotina espera a janela de entrega e fica na fila de propósito (available_at no futuro).
                ->where('available_at', '<', now()->subHours(2)->timestamp)
                ->count();

            return $presos === 0;
        } catch (\Throwable) {
            return true;
        }
    }

    private function discoGravavel(): bool
    {
        try {
            $disco = Storage::disk(config('cerne.documents.disk'));
            $sonda = config('cerne.documents.path').'/.sonda';
            $disco->put($sonda, 'ok');
            $lido = $disco->get($sonda) === 'ok';
            $disco->delete($sonda);

            return $lido;
        } catch (\Throwable) {
            return false;
        }
    }
}
