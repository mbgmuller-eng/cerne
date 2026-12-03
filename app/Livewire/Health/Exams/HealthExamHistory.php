<?php

namespace App\Livewire\Health\Exams;

use App\Enums\ProcessingStatus;
use App\Livewire\Concerns\RequiresActiveProfile;
use App\Livewire\Concerns\RequiresPersonalHealth;
use App\Livewire\Health\Exams\Concerns\FindsExamPeople;
use App\Models\HealthExamReading;
use App\Models\HealthExamReport;
use App\Services\HealthExamReadingService;
use App\Support\Forms\FormConsequence;
use App\Support\Health\ExamCatalog;
use App\Support\ProfileContext;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Laudos antigos: subir vários de uma vez (PDF ou foto, de qualquer ano, sem pedido nem consulta), conferir um a um e ver o histórico por
 * ano. Cada arquivo segue o caminho de sempre: leitura por IA, revisão da pessoa, e só então vira resultado e vai para os Documentos.
 */
#[Layout('components.layouts.app')]
class HealthExamHistory extends Component
{
    use FindsExamPeople, RequiresActiveProfile, RequiresPersonalHealth, WithFileUploads;

    #[Url(as: 'pessoa')]
    public string $memberId = '';

    #[Url(as: 'area')]
    public string $area = '';

    /** O que o navegador acabou de entregar: passa para a fila (assim dá para escolher arquivos em mais de uma vez). */
    public array $novos = [];

    /** @var array<int, \Livewire\Features\SupportFileUploads\TemporaryUploadedFile> os arquivos esperando o envio */
    public array $fila = [];

    /** @var array{enviados: int, repetidos: list<string>, falhas: list<string>, sobra: int}|null o que aconteceu no último envio */
    public ?array $resultado = null;

    public function mount(): void
    {
        $this->redirectOrAbortWithoutProfile();
        $this->abortUnlessHealthParticipant();
    }

    public function updatedNovos(): void
    {
        $this->resultado = null;
        $this->resetErrorBag();

        foreach ($this->novos as $arquivo) {
            $nome = $arquivo->getClientOriginalName();

            if (! in_array((string) ($arquivo->getMimeType() ?? $arquivo->getClientMimeType()), HealthExamReadingService::MIME_TYPES, true)) {
                $this->addError('novos', $nome.': envie PDF ou foto (JPG, PNG ou WEBP).');

                continue;
            }

            if ($arquivo->getSize() > config('cerne.ai.max_upload_mb') * 1024 * 1024) {
                $this->addError('novos', $nome.': o arquivo passa de '.config('cerne.ai.max_upload_mb').' MB.');

                continue;
            }

            // O mesmo arquivo escolhido duas vezes na mesma fila só entra uma.
            if (collect($this->fila)->contains(fn ($f) => $f->getClientOriginalName() === $nome && $f->getSize() === $arquivo->getSize())) {
                continue;
            }

            $this->fila[] = $arquivo;
        }

        $this->novos = [];
    }

    public function removeFromQueue(int $posicao): void
    {
        unset($this->fila[$posicao]);
        $this->fila = array_values($this->fila);
        $this->resultado = null;
    }

    public function send(HealthExamReadingService $leitor): void
    {
        $this->resetErrorBag();

        if ($this->fila === []) {
            $this->addError('fila', 'Escolha os arquivos antes de enviar.');

            return;
        }

        $membro = $this->personOrFail($this->memberId);
        $perfilId = (string) app(ProfileContext::class)->profileId();
        $cabem = max(0, (int) config('cerne.ai.exam_reads_per_day') - $leitor->readsToday($perfilId));

        $enviados = 0;
        $repetidos = [];
        $falhas = [];
        $sobra = [];

        foreach ($this->fila as $arquivo) {
            $nome = $arquivo->getClientOriginalName();

            if ($enviados >= $cabem) {
                $sobra[] = $arquivo;

                continue;
            }

            $hash = @hash_file('sha256', $arquivo->getRealPath());

            if (is_string($hash) && $leitor->alreadySent($membro->id, $hash) !== null) {
                $repetidos[] = $nome;

                continue;
            }

            try {
                $leitor->request($membro, null, $arquivo, $this->author());
                $enviados++;
            } catch (InvalidArgumentException $e) {
                $falhas[] = $nome.': '.$e->getMessage();
            }
        }

        $this->fila = $sobra;
        $this->resultado = ['enviados' => $enviados, 'repetidos' => $repetidos, 'falhas' => $falhas, 'sobra' => count($sobra)];
    }

    public function render(HealthExamReadingService $leitor)
    {
        $pessoas = $this->people();

        // O id vem da URL: só vale quem a pessoa que olha enxerga.
        if ($pessoas->firstWhere('id', $this->memberId) === null) {
            $this->memberId = $this->defaultPersonId();
        }

        $perfilId = (string) app(ProfileContext::class)->profileId();
        $leituras = HealthExamReading::query()->where('source_path', '!=', '')->whereNull('request_id')->with('member')->oldest()->get();
        $laudos = $this->reports();
        $areas = $laudos->pluck('area')->unique()->sort()->values();

        if ($this->area !== '' && ! $areas->contains($this->area)) {
            $this->area = '';
        }

        return view('livewire.health.exams.health-exam-history', [
            'pessoas' => $pessoas,
            'disponivel' => $leitor->available(),
            'podeEscrever' => $this->canWriteFor($this->memberId),
            'restantes' => max(0, (int) config('cerne.ai.exam_reads_per_day') - $leitor->readsToday($perfilId)),
            'limite' => (int) config('cerne.ai.exam_reads_per_day'),
            'leituras' => $leituras,
            'prontas' => $leituras->where('status', ProcessingStatus::Completed)->count(),
            'lendo' => $leituras->whereIn('status', [ProcessingStatus::Pending, ProcessingStatus::Processing])->count(),
            'primeira' => $leitor->nextToReview(),
            'areas' => $areas,
            'anos' => $laudos->when($this->area !== '', fn (Collection $c) => $c->where('area', $this->area))->groupBy(fn (array $l) => $l['report']->performed_on->format('Y')),
            'total' => $laudos->count(),
            'variasPessoas' => $pessoas->count() > 1,
            'consequencia' => FormConsequence::examReading(),
        ]);
    }

    /**
     * Os laudos guardados da pessoa, do mais novo para o mais antigo, cada um com a sua área. A área não é gravada: sai do catálogo pelo nome do
     * exame (laudo de conclusão) ou pelo primeiro resultado que o catálogo conhece (laudo de valores); o que não casa é "Outros".
     *
     * @return Collection<int, array{report: HealthExamReport, area: string}>
     */
    private function reports(): Collection
    {
        return HealthExamReport::query()->with(['values', 'document'])->where('member_id', $this->memberId)
            ->orderByDesc('performed_on')->orderByDesc('created_at')->get()
            ->map(fn (HealthExamReport $r) => ['report' => $r, 'area' => self::areaOf($r)]);
    }

    public static function areaOf(HealthExamReport $laudo): string
    {
        $tipo = null;

        if ($laudo->isValues()) {
            foreach ($laudo->values as $valor) {
                $nome = (string) $valor->name;
                $exame = ExamCatalog::markerFor($nome)['exam'] ?? ExamCatalog::examFor($nome);
                $tipo = $exame !== null ? ExamCatalog::categoryOf($exame) : null;

                if ($tipo !== null) {
                    break;
                }
            }
        } else {
            $tipo = ExamCatalog::categoryOf((string) $laudo->exam_name);
        }

        return ExamCatalog::CATEGORIES[$tipo ?? 'other'][0];
    }
}
