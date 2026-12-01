/**
 * Push do navegador: inscrição, estado real do aparelho, aviso de teste e saída da conta.
 *
 * Nada pede permissão ao carregar a página: só `window.cernePush.enable()`, chamado por um toque da pessoa. O que roda sozinho é a
 * SINCRONIZAÇÃO (quem já ligou o push e já deu a permissão): ela refaz a inscrição que o aparelho perdeu, sem perguntar nada, e avisa o
 * servidor no máximo uma vez por dia por aparelho.
 *
 * O servidor só sabe do aparelho pelo que este arquivo envia. Por isso, ao SAIR da conta, o aparelho é solto (senão os avisos de quem saiu
 * continuariam chegando a quem usar o aparelho depois: eles trazem título de consulta e de conta).
 */
const DAY = 24 * 60 * 60 * 1000;

const meta = (name) => document.querySelector(`meta[name="${name}"]`)?.content ?? '';

function urlBase64ToUint8Array(base64String) {
    const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
    const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
    const rawData = window.atob(base64);

    return Uint8Array.from([...rawData].map((char) => char.charCodeAt(0)));
}

/** iPhone e iPad só têm push com o Cerne instalado na tela inicial (regra do iOS). */
function needsInstall() {
    const isApple = /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    const installed = window.navigator.standalone === true || window.matchMedia?.('(display-mode: standalone)').matches;

    return isApple && !installed;
}

function supported() {
    return 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
}

const memory = {
    read(key) {
        try { return JSON.parse(localStorage.getItem(key) ?? 'null'); } catch { return null; }
    },
    write(key, value) {
        try { localStorage.setItem(key, JSON.stringify(value)); } catch { /* sem armazenamento: só perde o "uma vez por dia" */ }
    },
};

async function currentSubscription() {
    const registration = await navigator.serviceWorker.ready;

    return { registration, subscription: await registration.pushManager.getSubscription() };
}

async function subscribe(registration) {
    const key = meta('vapid-public-key');

    if (!key) {
        throw new Error('sem-chave');
    }

    const options = { userVisibleOnly: true, applicationServerKey: urlBase64ToUint8Array(key) };

    try {
        return await registration.pushManager.subscribe(options);
    } catch (error) {
        // Inscrição antiga feita com outra chave (a chave do servidor mudou): solta e faz de novo.
        const old = await registration.pushManager.getSubscription();

        if (!old) {
            throw error;
        }

        await old.unsubscribe();

        return registration.pushManager.subscribe(options);
    }
}

async function tellServer(subscription) {
    const response = await fetch('/preferencias/push', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': meta('csrf-token'), Accept: 'application/json' },
        body: JSON.stringify(subscription.toJSON()),
    });

    return response.ok;
}

// "Desativar neste aparelho" fica lembrado no aparelho: sem isso a sincronização o reinscreveria no próximo acesso.
const offKey = () => `cerne.push.off.${meta('push-user')}`;

const push = {
    /**
     * Como está ESTE aparelho: 'ativo', 'desligado' (dá para ligar), 'bloqueado' (a pessoa negou no navegador), 'precisa-instalar' (iPhone fora da
     * tela inicial) ou 'sem-suporte'.
     */
    async status() {
        if (needsInstall()) {
            return { state: 'precisa-instalar' };
        }

        if (!supported()) {
            return { state: 'sem-suporte' };
        }

        if (Notification.permission === 'denied') {
            return { state: 'bloqueado' };
        }

        if (Notification.permission !== 'granted') {
            return { state: 'desligado' };
        }

        const { subscription } = await currentSubscription();

        return { state: subscription && meta('push-wanted') === '1' ? 'ativo' : 'desligado' };
    },

    /** Liga o push neste aparelho. Devolve { ok, state } e, se falhar, { ok: false, reason } (nunca em silêncio). */
    async enable() {
        const before = await push.status();

        if (before.state === 'precisa-instalar' || before.state === 'sem-suporte' || before.state === 'bloqueado') {
            return { ok: false, reason: before.state };
        }

        const permission = Notification.permission === 'granted' ? 'granted' : await Notification.requestPermission();

        if (permission !== 'granted') {
            return { ok: false, reason: permission === 'denied' ? 'bloqueado' : 'nao-autorizado' };
        }

        try {
            const { registration, subscription } = await currentSubscription();
            const active = subscription ?? (await subscribe(registration));

            if (!(await tellServer(active))) {
                return { ok: false, reason: 'servidor' };
            }

            memory.write(`cerne.push.${meta('push-user')}`, { endpoint: active.endpoint, at: Date.now() });
            memory.write(offKey(), null);
            document.querySelector('meta[name="push-wanted"]')?.setAttribute('content', '1');
            window.dispatchEvent(new CustomEvent('cerne:push', { detail: { state: 'ativo' } }));

            return { ok: true, state: 'ativo' };
        } catch {
            return { ok: false, reason: 'erro' };
        }
    },

    /** "Desativar neste aparelho": solta a inscrição daqui e do servidor. Os outros aparelhos da pessoa continuam recebendo. */
    async disable() {
        try {
            memory.write(offKey(), true);
            const { subscription } = await currentSubscription();

            if (subscription) {
                const endpoint = subscription.endpoint;
                await subscription.unsubscribe();

                const response = await fetch('/preferencias/push', {
                    method: 'DELETE',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': meta('csrf-token'), Accept: 'application/json' },
                    body: JSON.stringify({ endpoint }),
                });

                if (response.ok) {
                    document.querySelector('meta[name="push-wanted"]')?.setAttribute('content', (await response.json()).wanted ? '1' : '0');
                }
            }

            window.dispatchEvent(new CustomEvent('cerne:push'));

            return { ok: true };
        } catch {
            return { ok: false };
        }
    },

    /** Manda um aviso de teste para os aparelhos da pessoa e devolve { devices, sent, failed, expired }. */
    async test() {
        const response = await fetch('/preferencias/push/teste', {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': meta('csrf-token'), Accept: 'application/json' },
        });

        if (!response.ok) {
            throw new Error('teste');
        }

        return response.json();
    },

    /**
     * Quem já ligou o push (e já deu a permissão) fica com o aparelho em dia: refaz a inscrição perdida e avisa o servidor de novo, no máximo
     * uma vez por dia por aparelho. Nunca pede permissão.
     */
    async sync(force = false) {
        const user = meta('push-user');

        // Quem desativou ESTE aparelho de propósito não é reinscrito (os outros aparelhos da pessoa seguem valendo).
        if (!user || meta('push-wanted') !== '1' || !supported() || needsInstall() || Notification.permission !== 'granted' || memory.read(offKey())) {
            return;
        }

        try {
            const { registration, subscription } = await currentSubscription();
            const active = subscription ?? (await subscribe(registration));
            const last = memory.read(`cerne.push.${user}`);

            if (!force && last?.endpoint === active.endpoint && Date.now() - last.at < DAY) {
                return;
            }

            if (await tellServer(active)) {
                memory.write(`cerne.push.${user}`, { endpoint: active.endpoint, at: Date.now() });
            }
        } catch {
            /* sem rede ou sem permissão: tenta de novo na próxima vez que o app abrir */
        }
    },
};

window.cernePush = push;
// Nome antigo, usado pelo interruptor de Minha conta.
window.cerneSubscribeToPush = () => push.enable();

// Sair da conta: solta o aparelho (o servidor apaga a inscrição pelo endereço exato) antes de enviar o formulário.
document.addEventListener('submit', (event) => {
    const form = event.target;

    if (!(form instanceof HTMLFormElement) || form.dataset.pushReleased || !supported()) {
        return;
    }

    if (!new URL(form.action, window.location.href).pathname.endsWith('/sair')) {
        return;
    }

    event.preventDefault();

    const release = async () => {
        const { subscription } = await currentSubscription();

        if (subscription) {
            const field = document.createElement('input');
            field.type = 'hidden';
            field.name = 'push_endpoint';
            field.value = subscription.endpoint;
            form.appendChild(field);
            await subscription.unsubscribe();
        }
    };

    // Sem demorar a saída: se o navegador não responder em 2 segundos, sai assim mesmo.
    Promise.race([release(), new Promise((resolve) => setTimeout(resolve, 2000))])
        .catch(() => {})
        .finally(() => {
            form.dataset.pushReleased = '1';
            HTMLFormElement.prototype.submit.call(form);
        });
});

window.addEventListener('load', () => push.sync());
document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
        push.sync();
    }
});

/**
 * O que as duas telas (cartão da Visão geral e Minha conta) têm em comum: o estado real do aparelho, ligar, testar e a mensagem de cada falha.
 * Nada é gravado no servidor daqui além do que o `window.cernePush` já grava.
 */
function deviceScreen() {
    return {
        state: 'carregando',
        phase: 'inicio', // inicio | conferir | enviado | nao-chegou
        message: '',
        busy: false,
        confirmed: false,
        refreshServer: false, // só em Minha conta, onde a contagem de aparelhos vem do servidor

        async init() {
            await this.refresh();
            window.addEventListener('cerne:push', () => this.refresh());
        },

        async refresh() {
            this.state = (await window.cernePush.status()).state;
        },

        async enable() {
            this.busy = true;
            this.message = '';
            const result = await window.cernePush.enable();
            this.busy = false;

            if (result.ok) {
                this.phase = 'conferir';
                await this.refresh();
                if (this.refreshServer) { this.$wire?.$refresh?.(); }

                return;
            }

            await this.refresh();
            this.message = {
                'nao-autorizado': 'Você não autorizou os avisos. Toque em Ativar de novo quando quiser.',
                servidor: 'Não foi possível ativar agora. Tente de novo em instantes.',
                erro: 'Este navegador não conseguiu ativar os avisos. Tente de novo ou use outro navegador.',
            }[result.reason] ?? '';
        },

        async test() {
            this.busy = true;
            this.message = '';

            try {
                const result = await window.cernePush.test();
                this.busy = false;

                if (result.devices === 0) {
                    this.message = 'Nenhum aparelho está inscrito. Toque em Ativar de novo.';
                    this.phase = 'inicio';
                } else if (result.sent > 0) {
                    this.phase = 'enviado';
                } else if (result.expired > 0) {
                    this.message = 'O serviço de avisos não reconhece mais este aparelho. Toque em Ativar de novo.';
                    this.phase = 'inicio';
                } else {
                    this.message = 'O envio falhou agora. Tente de novo em instantes.';
                    this.phase = 'conferir';
                }
            } catch {
                this.busy = false;
                this.message = 'Não foi possível enviar o teste agora. Tente de novo em instantes.';
            }

            await this.refresh();
            if (this.refreshServer) { this.$wire?.$refresh?.(); }
        },

        async disable() {
            this.busy = true;
            await window.cernePush.disable();
            this.busy = false;
            this.phase = 'inicio';
            this.message = '';
            await this.refresh();
            if (this.refreshServer) { this.$wire?.$refresh?.(); }
        },

        arrived() {
            this.phase = 'inicio';
            this.confirmed = true;
            setTimeout(() => { this.confirmed = false; }, 5000);
        },
    };
}

document.addEventListener('alpine:init', () => {
    Alpine.data('pushConta', () => ({ ...deviceScreen(), refreshServer: true }));

    // O cartão da Visão geral: só enquanto este aparelho não recebe avisos. "Agora não" volta em 14 dias, "Não quero" não volta (e quem desativou
    // este aparelho em Minha conta também não é incomodado). Tudo só neste aparelho: é uma conveniência, não uma configuração da conta.
    Alpine.data('pushCartao', () => ({
        ...deviceScreen(),
        silenced: false,

        async init() {
            const kept = memory.read(`cerne.push.cartao.${meta('push-user')}`);
            this.silenced = Boolean(memory.read(offKey())) || kept?.never === true || (kept?.until ?? 0) > Date.now();
            await this.refresh();
            window.addEventListener('cerne:push', () => this.refresh());
        },

        get visible() {
            if (this.confirmed) {
                return true;
            }

            if (this.silenced || ['carregando', 'sem-suporte'].includes(this.state)) {
                return false;
            }

            return this.state !== 'ativo' || this.phase !== 'inicio';
        },

        later() {
            memory.write(`cerne.push.cartao.${meta('push-user')}`, { until: Date.now() + 14 * DAY });
            this.silenced = true;
        },

        never() {
            memory.write(`cerne.push.cartao.${meta('push-user')}`, { never: true });
            this.silenced = true;
        },

        notNow() {
            this.phase = 'inicio';
            this.silenced = true;
        },
    }));
});
