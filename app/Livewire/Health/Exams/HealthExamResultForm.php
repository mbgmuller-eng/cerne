<?php

namespace App\Livewire\Health\Exams;

use App\Enums\ProcessingStatus;
use App\Livewire\Concerns\RequiresActiveProfile;
use App\Livewire\Concerns\RequiresPersonalHealth;
use App\Livewire\Health\Exams\Concerns\FindsExamPeople;
use App\Models\HealthExamReading;
use App\Models\HealthExamReport;
use App\Models\HealthExamRequest;
use App\Services\HealthExamForecastService;
use App\Services\HealthExamReadingService;
use App\Models\DocumentFolder;
use App\Services\DocumentFolderService;
use App\Services\HealthExamResultService;
use App\Support\Forms\FormConsequence;
use App\Support\Health\ExamCatalog;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * A revisão de um resultado: o que a leitura do PDF trouxe (para conferir) ou o que a pessoa digita à mão. Nada é gravado como resultado antes
 * de salvar aqui.
 */
#[Layout('components.layouts.app')]
class HealthExamResultForm extends Component
{
    use FindsExamPeople, \App\Livewire\Health\Concerns\PicksHealthProfessional, RequiresActiveProfile, RequiresPersonalHealth;

    #[Locked]
    public ?string $readingId = null;

    #[Locked]
    public ?string $pedidoId = null;

    /** Corrigir um laudo que já foi guardado (e não conferir uma leitura nem digitar um novo). */
    #[Locked]
    public ?string $reportId = null;

    /** O tipo que o laudo tinha ao abrir: trocar de tipo troca o que ele guarda, e a tela avisa. */
    #[Locked]
    public string $originalKind = '';

    /** O compromisso sem pedido que este resultado resolve (digitação aberta pela Agenda). */
    #[Locked]
    public ?string $appointmentId = null;

    /** @var list<string> os exames em cujo botão a pessoa tocou: vêm marcados na revisão */
    #[Locked]
    public array $askedItemIds = [];

    /** O formulário já recebeu o que a leitura trouxe (ou o ponto de partida da digitação): o que a pessoa corrige não é sobrescrito. */
    #[Locked]
    public bool $loaded = false;

    /** Veio da fila de laudos antigos: salvar, deixar para depois ou descartar leva ao próximo laudo pronto. */
    #[Url(as: 'fila')]
    public bool $inQueue = false;

    /** A pasta dos Documentos onde o arquivo do laudo vai. Na fila, a escolha acompanha a pessoa de um laudo para o próximo (`?pasta=`). */
    #[Url(as: 'pasta')]
    public string $folderId = '';

    public string $memberId = '';

    public string $kind = HealthExamReport::KIND_VALUES;

    public string $performedOn = '';

    public string $lab = '';

    public string $doctor = '';

    public string $examName = '';

    public string $conclusion = '';

    public string $highlight = '';

    public string $readingNotes = '';

    /** @var list<array{name: string, value: string, unit: string, reference: string, doubt: string, on: bool}> */
    public array $values = [];

    /** @var list<string> */
    public array $itemIds = [];

    public function mount(?string $leitura = null, ?string $laudo = null): void
    {
        $this->redirectOrAbortWithoutProfile();
        $this->abortUnlessHealthParticipant();
        // Quem assina um laudo (um radiologista, por exemplo) raramente é o médico da pessoa: só guarda se ela marcar.
        $this->resetProfessional(null, false);

        if ($laudo !== null) {
            // O id vem do endereço: o escopo do model só entrega o laudo de quem a pessoa enxerga (senão 404).
            $guardado = HealthExamReport::query()->with('values')->findOrFail($laudo);
            abort_unless($this->canWriteFor($guardado->member_id), 403);

            $this->reportId = $guardado->id;
            $this->memberId = $guardado->member_id;
            $this->pedidoId = $guardado->request_id !== null ? HealthExamRequest::query()->whereKey($guardado->request_id)->value('id') : null;
            $this->originalKind = $guardado->kind;
            $this->kind = $guardado->kind;
            $this->performedOn = $guardado->performed_on->toDateString();
            $this->lab = (string) $guardado->lab;
            $this->doctor = (string) $guardado->doctor;
            $this->examName = (string) $guardado->exam_name;
            $this->conclusion = (string) $guardado->conclusion;
            $this->highlight = (string) $guardado->highlight;
            $this->values = $guardado->values->map(fn ($v) => [
                'name' => (string) $v->name, 'value' => (string) $v->value, 'unit' => (string) $v->unit, 'reference' => (string) $v->reference, 'doubt' => '', 'on' => true,
            ])->all();
            $this->loaded = true;

            if ($this->values === []) {
                $this->values = [$this->blankRow()];
            }

            return;
        }

        $pedidos = request()->query('exames');
        $this->askedItemIds = is_string($pedidos) && $pedidos !== '' ? array_values(array_filter(explode(',', $pedidos))) : [];

        if ($leitura !== null) {
            $registro = HealthExamReading::query()->findOrFail($leitura);
            $this->readingId = $registro->id;
            $this->pedidoId = $registro->request_id !== null ? HealthExamRequest::query()->whereKey($registro->request_id)->value('id') : null;
            $this->memberId = $registro->member_id;

            return;
        }

        $pedido = ($id = request()->query('pedido')) && is_string($id) ? HealthExamRequest::query()->findOrFail($id) : null;
        $this->pedidoId = $pedido?->id;
        $compromisso = $pedido === null && ($id = request()->query('compromisso')) && is_string($id)
            ? app(HealthExamForecastService::class)->awaitingWithoutOrder($id)
            : null;
        $this->appointmentId = $compromisso?->id;
        $this->memberId = $pedido?->member_id ?? $compromisso?->member_id ?? $this->defaultPersonId();
        abort_unless($this->canWriteFor($this->memberId), 403);

        $this->startBlank($pedido);

        if ($compromisso !== null) {
            $this->performedOn = $compromisso->scheduled_at->toDateString();
            $this->examName = mb_substr($compromisso->title, 0, 160);
            $this->lab = mb_substr((string) $compromisso->location, 0, 160);
        }

        $this->itemIds = $this->askedIn($pedido);
    }

    /** Só os exames deste pedido que ainda esperam resultado: os ids vêm do endereço. @return list<string> */
    private function askedIn(?HealthExamRequest $pedido): array
    {
        return $pedido === null || $this->askedItemIds === []
            ? []
            : $pedido->items()->whereNull('report_id')->whereIn('id', $this->askedItemIds)->pluck('id')->all();
    }

    public function addRow(): void
    {
        if (count($this->values) < HealthExamResultService::MAX_VALUES) {
            $this->values[] = $this->blankRow();
        }
    }

    public function removeRow(int $posicao): void
    {
        array_splice($this->values, $posicao, 1);
    }

    public function save(HealthExamResultService $resultados, HealthExamReadingService $leitor): void
    {
        $this->validate([
            'kind' => ['required', 'in:values,report'],
            'performedOn' => ['required', 'date', 'before_or_equal:today', 'after:1900-01-01'],
            'lab' => ['nullable', 'string', 'max:160'],
            'doctor' => ['nullable', 'string', 'max:160'],
            'examName' => ['nullable', 'string', 'max:160', 'required_if:kind,report'],
            'conclusion' => ['nullable', 'string', 'max:4000', 'required_if:kind,report'],
            'highlight' => ['nullable', 'string', 'max:300'],
            'values' => ['array', 'max:'.HealthExamResultService::MAX_VALUES],
            'values.*.name' => ['nullable', 'string', 'max:160'],
            'values.*.value' => ['nullable', 'string', 'max:120'],
            'values.*.unit' => ['nullable', 'string', 'max:60'],
            'values.*.reference' => ['nullable', 'string', 'max:300'],
            'itemIds' => ['array'],
            'folderId' => ['nullable', 'string', $this->folderRule()],
        ], [
            'examName.required_if' => 'Informe o nome do exame.',
            'conclusion.required_if' => 'Copie a conclusão do laudo.',
        ], ['folderId' => 'pasta', 'performedOn' => 'data do exame', 'lab' => 'local', 'doctor' => 'médico', 'examName' => 'exame', 'conclusion' => 'conclusão', 'highlight' => 'medida em destaque']);

        $dados = [
            'kind' => $this->kind, 'performed_on' => $this->performedOn, 'lab' => $this->lab, 'doctor' => $this->doctor,
            'exam_name' => $this->examName, 'conclusion' => $this->conclusion, 'highlight' => $this->highlight,
            'values' => array_values(array_filter($this->values, fn (array $v) => (bool) ($v['on'] ?? true))),
        ];
        $itens = array_values($this->itemIds);

        try {
            if ($this->reportId !== null) {
                $guardado = HealthExamReport::query()->findOrFail($this->reportId);
                abort_unless($this->canWriteFor($guardado->member_id), 403);
                $dados['professional_id'] = $this->resolveProfessional($guardado->member_id, $this->doctor);
                $resultados->update($guardado, $dados, $this->author());
            } elseif ($this->readingId !== null) {
                $leitura = HealthExamReading::query()->findOrFail($this->readingId);
                $dados['professional_id'] = $this->resolveProfessional($leitura->member_id, $this->doctor);
                $leitor->confirm($leitura, $dados, $itens, $this->author(), $this->folderId !== '' ? $this->folderId : null);
            } else {
                $pedido = $this->pedidoId !== null ? HealthExamRequest::query()->findOrFail($this->pedidoId) : null;
                $membro = $this->personOrFail($pedido?->member_id ?? $this->memberId);
                $dados['professional_id'] = $this->resolveProfessional($membro->id, $this->doctor);
                $previsao = app(HealthExamForecastService::class);
                $compromisso = $this->appointmentId !== null ? $previsao->awaitingWithoutOrder($this->appointmentId, $membro->id) : null;

                DB::transaction(function () use ($resultados, $previsao, $membro, $pedido, $dados, $itens, $compromisso): void {
                    $laudo = $resultados->save($membro, $pedido, $dados, $itens, $this->author());

                    if ($compromisso !== null) {
                        $previsao->attachReport($compromisso, $laudo);
                    }
                });
            }
        } catch (InvalidArgumentException $e) {
            $this->addError('form', $e->getMessage());

            return;
        }

        $this->finish(
            $this->reportId !== null ? 'Resultado atualizado.' : 'Resultado salvo.',
            $this->reportId !== null ? $this->afterReportRoute() : ($this->pedidoId !== null ? route('health.exams.show', $this->pedidoId) : route('health.exams.results')),
        );
    }

    /** Excluir o laudo guardado: os valores saem junto, os exames do pedido voltam a esperar e o arquivo continua nos Documentos. */
    public function deleteReport(HealthExamResultService $resultados): void
    {
        abort_if($this->reportId === null, 404);

        $guardado = HealthExamReport::query()->findOrFail($this->reportId);
        abort_unless($this->canWriteFor($guardado->member_id), 403);
        $resultados->delete($guardado);

        $this->finish('Resultado excluído. O arquivo continua nos Documentos.', $this->afterReportRoute());
    }

    /** De volta ao pedido, se o laudo veio de um; os laudos antigos não têm pedido e voltam ao histórico da pessoa. */
    private function afterReportRoute(): string
    {
        return $this->pedidoId !== null
            ? route('health.exams.show', $this->pedidoId)
            : route('health.exams.history', ['pessoa' => $this->memberId]);
    }

    /**
     * Depois de salvar, guardar só o arquivo ou descartar: na fila de laudos antigos segue para o próximo pronto (ou, acabando, para o histórico);
     * fora dela vai para onde sempre foi.
     */
    private function finish(string $mensagem, string $destino): void
    {
        $proxima = $this->inQueue && $this->readingId !== null ? app(HealthExamReadingService::class)->nextToReview($this->readingId) : null;

        session()->flash('status', $mensagem);
        $this->redirect(
            $proxima !== null
                ? route('health.exams.reading', ['leitura' => $proxima->id, 'fila' => 1] + ($this->folderId !== '' ? ['pasta' => $this->folderId] : []))
                : ($this->inQueue ? route('health.exams.history') : $destino),
            navigate: true,
        );
    }

    public function keepFile(HealthExamReadingService $leitor): void
    {
        $this->validate(['folderId' => ['nullable', 'string', $this->folderRule()]], [], ['folderId' => 'pasta']);

        try {
            $leitor->keepFileOnly(HealthExamReading::query()->findOrFail($this->readingId), $this->author(), $this->folderId !== '' ? $this->folderId : null);
        } catch (InvalidArgumentException $e) {
            $this->addError('form', $e->getMessage());

            return;
        }

        $this->finish('O arquivo foi guardado nos Documentos. Nenhum resultado foi criado.', route('health.exams.index'));
    }

    public function discard(HealthExamReadingService $leitor): void
    {
        $leitor->discard(HealthExamReading::query()->findOrFail($this->readingId));

        $this->finish('Laudo descartado. O arquivo foi apagado.', $this->pedidoId !== null ? route('health.exams.show', $this->pedidoId) : route('health.exams.index'));
    }

    public function render(HealthExamReadingService $leitor)
    {
        $leitura = $this->readingId !== null ? HealthExamReading::query()->findOrFail($this->readingId) : null;
        $pedido = $this->pedidoId !== null ? HealthExamRequest::query()->with(['items'])->find($this->pedidoId) : null;

        if ($leitura !== null && ! $this->loaded && $leitura->isOpen()) {
            if ($leitura->status === ProcessingStatus::Completed && is_array($leitura->summary)) {
                $this->loadFrom($leitura->summary, $leitor, $pedido);
            } elseif ($leitura->status === ProcessingStatus::Failed) {
                // Não deu para ler: a pessoa digita, e o PDF vai junto ao salvar.
                $this->startBlank($pedido);
            }
        }

        // Pastas dos Documentos (só quem enxerga pastas: o cuidador não, a estrutura é do dono). Só faz sentido com arquivo para guardar.
        $arvore = $leitura !== null && $leitura->isOpen() ? app(DocumentFolderService::class)->flatTree() : collect();

        $guardado = $this->reportId !== null ? HealthExamReport::query()->with('document')->findOrFail($this->reportId) : null;
        $marcados = count(array_filter($this->values, fn (array $v) => (bool) $v['on'] && trim((string) $v['name']) !== '' && trim((string) $v['value']) !== ''));

        return view('livewire.health.exams.health-exam-result-form', [
            'campoProfissional' => $this->professionalField($this->memberId, $this->doctor),
            'leitura' => $leitura,
            'pedido' => $pedido,
            'esperando' => $leitura !== null && $leitura->isOpen() && in_array($leitura->status, [ProcessingStatus::Pending, ProcessingStatus::Processing], true),
            'encerrada' => $leitura !== null && ! $leitura->isOpen(),
            'podeEscrever' => $this->canWriteFor($this->memberId),
            'guardado' => $guardado,
            'pessoas' => $pedido === null && $leitura === null && $guardado === null ? $this->people() : collect(),
            'nomeDaPessoa' => $this->people()->firstWhere('id', $this->memberId)?->name,
            'itensAbertos' => $pedido?->items->whereNull('report_id')->values() ?? collect(),
            'proxima' => $this->inQueue && $leitura !== null ? $leitor->nextToReview($leitura->id) : null,
            'faltam' => $this->inQueue && $leitura !== null ? max(0, $leitor->toReviewCount() - ($leitura->isOpen() && $leitura->status === ProcessingStatus::Completed ? 1 : 0)) : 0,
            'parecido' => $leitura !== null && $leitura->isOpen() && $this->loaded && $this->performedOn !== ''
                ? $leitor->similarReport($this->memberId, $this->performedOn, $this->kind, $this->examName, $this->values)
                : null,
            'arvoreDePastas' => $arvore,
            'consequencia' => $guardado !== null
                ? FormConsequence::examResultEdit($this->kind, $marcados, $this->originalKind !== '' && $this->originalKind !== $this->kind, $guardado->document !== null, $pedido !== null)
                : FormConsequence::examResult($this->kind, $marcados, count($this->itemIds), $leitura !== null, $pedido !== null, $arvore->firstWhere('pasta.id', $this->folderId)['caminho'] ?? null),
        ]);
    }

    /** A pasta vem do navegador: só vale uma que exista NESTE perfil (o escopo do model confere). */
    private function folderRule(): \Closure
    {
        return function (string $atributo, mixed $valor, \Closure $falhar): void {
            if ($valor !== '' && $valor !== null && ! DocumentFolder::query()->whereKey($valor)->exists()) {
                $falhar('A pasta escolhida não existe mais.');
            }
        };
    }

    protected function professionalPersonId(): string
    {
        return $this->memberId;
    }

    protected function applyProfessional(\App\Models\HealthProfessional $profissional): void
    {
        $this->doctor = $profissional->name;
    }

    /** @param  array<string, mixed>  $resumo */
    private function loadFrom(array $resumo, HealthExamReadingService $leitor, ?HealthExamRequest $pedido): void
    {
        $this->kind = $resumo['kind'];
        $this->performedOn = $resumo['performed_on'];
        $this->lab = $resumo['lab'];
        $this->doctor = $resumo['doctor'];
        $this->examName = $resumo['exam_name'];
        $this->conclusion = $resumo['conclusion'];
        $this->highlight = $resumo['highlight'];
        $this->readingNotes = $resumo['notes'];
        $this->values = array_map(fn (array $v) => $v + ['on' => true], $resumo['values']);
        $this->itemIds = array_values(array_unique(array_merge($leitor->matchItems($pedido, $resumo), $this->askedIn($pedido))));
        $this->loaded = true;
    }

    /** Ponto de partida da digitação: uma linha para cada resultado que costuma vir nos exames pedidos, sem valor nenhum preenchido. */
    private function startBlank(?HealthExamRequest $pedido): void
    {
        $linhas = [];

        foreach ($pedido?->items()->whereNull('report_id')->get() ?? [] as $item) {
            $exame = ExamCatalog::examFor($item->name);

            foreach (['Hemoglobina', 'Glicemia de jejum', 'Colesterol total', 'HDL', 'LDL', 'Triglicerídeos'] as $marcador) {
                if ($exame !== null && ExamCatalog::markerFor($marcador)['exam'] === $exame) {
                    $linhas[$marcador] = $this->blankRow($marcador);
                }
            }

            if ($exame !== null && ($direto = ExamCatalog::markerFor($exame)) !== null && $direto['exam'] === $exame && ! isset($linhas[$direto['name']])) {
                $linhas[$direto['name']] = $this->blankRow($direto['name']);
            }
        }

        $this->values = $linhas !== [] ? array_values($linhas) : [$this->blankRow()];
        $this->loaded = true;
    }

    /** @return array{name: string, value: string, unit: string, reference: string, doubt: string, on: bool} */
    private function blankRow(string $nome = ''): array
    {
        return ['name' => $nome, 'value' => '', 'unit' => '', 'reference' => '', 'doubt' => '', 'on' => true];
    }
}
