<x-layouts.guest title="Consentimento para dados de saúde · Cerne">
    <h1 class="font-display text-2xl font-semibold text-slate-900 dark:text-white">Seus dados de saúde</h1>
    <p class="mt-2 text-sm text-slate-600 dark:text-slate-300">
        A área de Saúde guarda informações que a lei considera <strong>sensíveis</strong>: ficha de saúde (tipo sanguíneo, alergias, problemas de saúde, remédios, peso, altura e cintura com histórico), agenda de
        consultas e exames, itens de cuidado, check-ups e rotinas preventivas, pedidos de exame, resultados de exames, acompanhamentos de um problema de saúde (anotações, nota de dor e documentos ligados), programa de atividades
        (exercícios que você cadastra, presenças e nota de dor), limitações físicas, os seus médicos e profissionais, treinos de academia, o diário de atividades físicas (esporte, duração, distância, esforço, dor e batimento que você informar), as respostas de prontidão e a liberação médica que você informar, a meta de peso, o plano da semana, as atividades que você quer fazer (com o motivo e o histórico) e as suas preferências de treino, o programa de caminhada e corrida, e o local do corpo e o lado do que você sente, inclusive sem avaliação de um profissional. Por isso pedimos o seu consentimento específico para tratá-los.
    </p>

    <ul class="mt-4 space-y-2 text-sm text-slate-600 dark:text-slate-300">
        <li><strong>Para quê:</strong> só para você usar a área de Saúde e receber os avisos que você ligou (consulta, check-up, troca de item, revisão do treino).</li>
        <li><strong>Quem vê:</strong> você e a pessoa do seu casal que divide o perfil, que vê a ficha, a agenda, os itens de cuidado, os check-ups, os pedidos e resultados de exames, os acompanhamentos, o programa de atividades, as limitações físicas e a lista de médicos e profissionais. As medidas do corpo começam só suas: a pessoa do casal e quem acompanha você só as veem se você ligar o compartilhamento. Os treinos de academia, o diário de atividades, a meta de peso, as respostas de prontidão, o plano da semana, o que você quer fazer, as preferências de treino e o programa de caminhada e corrida são só seus. Se você convidar alguém para acompanhar a sua saúde, essa pessoa também vê, com o acesso que você escolher e só até você encerrá-lo. Consultor e corretor <strong>nunca</strong> veem.</li>
        <li><strong>QR Code de emergência:</strong> quem o escaneia vê, sem login, o tipo sanguíneo, as alergias, os problemas de saúde não resolvidos, os remédios em uso e os contatos. O peso e a altura, com a data, e as limitações físicas só aparecem se você ligar cada uma dessas opções. Você pode trocar o código quando quiser.</li>
        <li><strong>Como guardamos:</strong> os textos da ficha, as medidas do corpo, a meta de peso, as respostas de prontidão, os textos da agenda, dos check-ups, dos exames, dos acompanhamentos, do programa de atividades, das limitações físicas, da lista de profissionais e as anotações e objetivos das atividades ficam cifrados no banco.</li>
        <li><strong>Sugestões para o treino e plano da semana:</strong> havendo uma limitação salva, o Cerne sugere por precaução o que pausar ou adaptar, a partir do nome do exercício, e monta o plano da semana por regras fixas, sem inteligência artificial. Sem a liberação médica que as perguntas de prontidão pedem, o plano não progride. Não é avaliação nem prescrição, e nada muda sem a sua aprovação.</li>
        <li><strong>Leitura de laudo por inteligência artificial:</strong> só quando você envia o PDF de um laudo para leitura. O arquivo vai à Anthropic, fora do Brasil, e pode trazer o seu nome e documentos. Nada é guardado como resultado sem a sua revisão, e você pode digitar à mão em vez de enviar.</li>
        <li><strong>Seus direitos:</strong> você pode revogar este consentimento a qualquer momento em Minha conta (a área de Saúde fecha e os avisos param),
            baixar seus dados e apagar a conta, o que apaga também os dados de saúde.</li>
    </ul>

    <p class="mt-4 text-xs text-slate-500 dark:text-slate-400">
        Detalhes na <a href="{{ route('legal.privacy') }}" target="_blank" class="underline">Política de Privacidade</a>.
        Sem o consentimento, o restante do Cerne continua funcionando normalmente.
    </p>

    <form method="POST" action="{{ route('health.consent.store') }}" class="mt-6 space-y-4">
        @csrf
        <label class="flex items-start gap-3 text-sm text-slate-700 dark:text-slate-300">
            <input type="checkbox" name="consent" value="1" class="mt-1 h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
            <span>Consinto com o tratamento dos meus dados de saúde pelo Cerne, para as finalidades acima.</span>
        </label>
        @error('consent') <p class="text-xs text-red-700 dark:text-red-400">{{ $message }}</p> @enderror

        <button type="submit" class="btn-primary w-full py-2.5">Dar consentimento e continuar</button>
    </form>

    <a href="{{ route('dashboard') }}" class="mt-3 block text-center text-sm text-slate-500 underline dark:text-slate-400">Agora não</a>
</x-layouts.guest>
