(() => {
    const scope = location.origin + '/office/';
    const script = scope + 'staff-push-worker.js';
    const ownWorker = registration => registration?.scope === scope &&
        [registration.active, registration.installing, registration.waiting].some(worker => worker?.scriptURL === script);
    const supports = () => window.isSecureContext && 'Notification' in window && 'PushManager' in window && 'serviceWorker' in navigator;
    async function init(root) {
        if (root.dataset.initialized) return;
        root.dataset.initialized = 'yes';
        const text = root.querySelector('[data-push-status]');
        const buttons = [...root.querySelectorAll('button[data-push-action]')];
        let state, busy = false;
        const request = async (method, body, url = root.dataset.url) => {
            const response = await fetch(url, {method, credentials:'same-origin', cache:'no-store',
                headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]')?.content ?? ''},
                ...(body ? {body:JSON.stringify(body)} : {})});
            if (!response.ok) throw new Error('request');
            return response.json();
        };
        const registration = async () => {
            const result = await navigator.serviceWorker.getRegistration(scope);
            return ownWorker(result) ? result : null;
        };
        function render(message = '') {
            text.textContent = message || (!state?.enabled ? 'Служебный Push выключен системой.' :
                state.subscribed ? 'Это устройство подключено.' : 'Это устройство не подключено.');
            buttons.forEach(button => button.disabled = busy || !state ||
                (button.dataset.pushAction === 'subscribe' && (!state.enabled || state.subscribed || !supports())));
        }
        const body = () => ({owner_id:state.owner_id,scope:state.scope});
        async function refresh() {
            state = await request('GET');
            if (state.subscribed && supports()) {
                const reg = await registration();
                if (Notification.permission !== 'granted' || !reg || !await reg.pushManager.getSubscription()) {
                    await request('DELETE',{...body(),all:false});
                    state = await request('GET');
                }
            }
        }
        async function subscribe() {
            if (!supports() || Notification.permission === 'denied') throw new Error('permission');
            if (Notification.permission !== 'granted' && await Notification.requestPermission() !== 'granted') throw new Error('permission');
            if (!root.isConnected) return;
            let reg = await navigator.serviceWorker.getRegistration(scope);
            if (reg?.scope === scope && !ownWorker(reg)) throw new Error('worker');
            if (!ownWorker(reg)) reg = await navigator.serviceWorker.register(script,{scope:'/office/'});
            for (let count=0; count<30 && !reg.active; count++) await new Promise(resolve => setTimeout(resolve,100));
            if (!ownWorker(reg) || !reg.active || !root.isConnected) throw new Error('worker');
            const key = Uint8Array.from(atob(state.public_key.replace(/-/g,'+').replace(/_/g,'/').padEnd(Math.ceil(state.public_key.length/4)*4,'=')), char=>char.charCodeAt(0));
            let subscription = await reg.pushManager.getSubscription();
            if (subscription) {
                const existing = subscription.options.applicationServerKey;
                if (!existing || !new Uint8Array(existing).every((byte,index)=>byte===key[index]) || existing.byteLength!==key.byteLength) {
                    await subscription.unsubscribe(); subscription=null;
                }
            }
            subscription ??= await reg.pushManager.subscribe({userVisibleOnly:true,applicationServerKey:key});
            if (!root.isConnected) return;
            await request('POST',{...body(),...subscription.toJSON()});
        }
        async function revoke(all) {
            await request('DELETE',{...body(),all});
            if (supports()) {
                const reg=await registration(), subscription=await reg?.pushManager.getSubscription();
                if (subscription) await subscription.unsubscribe();
            }
        }
        for (const button of buttons) button.addEventListener('click', async () => {
            if (busy || !state) return;
            busy=true; render();
            try {
                if (button.dataset.pushAction === 'subscribe') await subscribe();
                else await revoke(button.dataset.pushAction === 'all');
                await refresh(); busy=false; render();
            } catch (_) { busy=false; render('Действие не подтверждено. Проверьте разрешение и связь, затем обновите страницу.'); }
        });
        try {
            await refresh(); render();
            const fragment=location.hash.match(/^#staff-push=(.+)$/);
            if (fragment) {
                history.replaceState(null,'',location.pathname+location.search);
                const result=await request('POST',{action:decodeURIComponent(fragment[1])},root.dataset.resolve);
                if (typeof result.web_path==='string' && result.web_path.startsWith('/office/') && !result.web_path.includes('\\')) location.replace(result.web_path);
            }
        } catch (_) { render('Уведомление или настройки недоступны. Обновите страницу.'); }
    }
    const scan=()=>document.querySelectorAll('[data-staff-push]').forEach(init);
    document.addEventListener('DOMContentLoaded',scan);
    document.addEventListener('livewire:navigated',scan);
    if(document.readyState!=='loading') scan();
})();
