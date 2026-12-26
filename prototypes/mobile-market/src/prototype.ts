/** Feasibility-only contracts. There is deliberately no production HTTP client or credential/token storage. */
export type Person = { id: number; name: string };
export type Order = { id: number; number: string; status: string };
export type Target = { type: 'order'; id: number } | { type: 'notifications' } | { type: 'account' };
export type FixtureSession = object; // Opaque in-memory fixture handle, NOT a production access token or cookie.
export type Login = { user: Person; session: FixtureSession };
export type FixtureIdentity = 'first' | 'second';

// Only the prototype's synthetic host/scheme. No actual domain association, no secrets, query or fragment.
export function parsePrototypeLink(raw: unknown): Target | null {
  if (typeof raw !== 'string' || raw.length > 200) return null;
  const match = /^(?:https:\/\/market-prototype\.example\.test\/|market-prototype:\/\/)(orders\/([1-9][0-9]{0,14})|notifications|account)$/.exec(raw);
  if (!match) return null;
  if (match[2]) return { type: 'order', id: Number(match[2]) };
  return match[1] === 'notifications' ? { type: 'notifications' } : { type: 'account' };
}

export class FixtureDenied extends Error { constructor() { super('Fixture request denied'); this.name = 'FixtureDenied'; } }
export interface PrototypeApi {
  // Shapes follow existing /auth/login and owner-scoped /orders/{id}, /notifications/summary.
  // The session handle is only a simulation of a future verified native session contract.
  login(identity: FixtureIdentity): Promise<Login>;
  logout(session: FixtureSession): Promise<void>;
  order(session: FixtureSession, id: number): Promise<Order>;
  notifications(session: FixtureSession): Promise<{ unread_count: number }>;
  registerFakePush(session: FixtureSession, consentRevision: number): Promise<void>;
  revokeFakePush(session: FixtureSession, consentRevision: number): Promise<void>;
}

export class FixtureApi implements PrototypeApi {
  private readonly sessions = new Map<FixtureSession, Person>();
  private readonly registrations = new Map<FixtureSession, number>();
  private readonly revokedThrough = new Map<FixtureSession, number>();
  async login(identity: FixtureIdentity): Promise<Login> {
    if (identity !== 'first' && identity !== 'second') throw new FixtureDenied();
    const user = identity === 'first' ? { id: 1, name: 'Тестовый покупатель A' } : { id: 2, name: 'Тестовый покупатель B' };
    const session = {}; this.sessions.set(session, user); return { user, session };
  }
  private owner(session: FixtureSession): Person {
    const user = this.sessions.get(session); if (!user) throw new FixtureDenied(); return user;
  }
  async logout(session: FixtureSession): Promise<void> { this.sessions.delete(session); this.registrations.delete(session); this.revokedThrough.delete(session); }
  async order(session: FixtureSession, id: number): Promise<Order> {
    const user = this.owner(session);
    if (id !== (user.id === 1 ? 101 : 202)) throw new FixtureDenied();
    return { id, number: `DEMO-${id}`, status: user.id === 1 ? 'В обработке' : 'Получен' };
  }
  async notifications(session: FixtureSession): Promise<{ unread_count: number }> {
    return { unread_count: this.owner(session).id === 1 ? 2 : 1 };
  }
  async registerFakePush(session: FixtureSession, consentRevision: number): Promise<void> {
    this.owner(session);
    if (consentRevision <= (this.revokedThrough.get(session) ?? 0)) throw new FixtureDenied();
    const current = this.registrations.get(session) ?? 0;
    if (consentRevision >= current) this.registrations.set(session, consentRevision);
  }
  async revokeFakePush(session: FixtureSession, consentRevision: number): Promise<void> {
    if (!this.sessions.has(session)) return;
    this.revokedThrough.set(session, Math.max(consentRevision, this.revokedThrough.get(session) ?? 0));
    if ((this.registrations.get(session) ?? 0) <= consentRevision) this.registrations.delete(session);
  }
  // Synthetic diagnostic only; not a device token, not public API, no actual notification delivery.
  get fakeActiveRegistrations(): number { return this.registrations.size; }
}

export type ProofState = {
  phase: 'signed-out' | 'signing-in' | 'signed-in'; user: Person | null; pending: Target | null;
  screen: 'account' | 'notifications' | 'order'; order: Order | null; unreadCount: number | null;
  push: 'off' | 'pending' | 'on'; message: string;
};
const initial = (): ProofState => ({ phase: 'signed-out', user: null, pending: null, screen: 'account', order: null, unreadCount: null, push: 'off', message: '' });

/** A generation is captured before every asynchronous operation. Late results cannot populate another account. */
export class ProofController {
  private state = initial();
  private readonly listeners = new Set<() => void>();
  private readonly api: PrototypeApi;
  private epoch = 0;
  private navigation = 0;
  private pushRevision = 0;
  private session: FixtureSession | null = null;
  constructor(api: PrototypeApi) { this.api = api; }
  getSnapshot = (): ProofState => this.state;
  subscribe = (fn: () => void): (() => void) => { this.listeners.add(fn); return () => {this.listeners.delete(fn);}; };
  private change(patch: Partial<ProofState>): void { this.state = {...this.state,...patch}; this.listeners.forEach(fn=>fn()); }
  private current(epoch: number, ref: FixtureSession): boolean { return this.epoch === epoch && this.session === ref; }

  async login(identity: FixtureIdentity): Promise<void> {
    const prior=this.session, priorRevision=this.pushRevision;
    const pending = this.state.phase === 'signed-out' ? this.state.pending : null;
    const epoch = ++this.epoch;
    this.session=null; this.navigation++; this.pushRevision++;
    this.change({...initial(),phase:'signing-in',pending,message:'Проверяем тестовый вход…'});
    try {
      if(prior) { await this.api.revokeFakePush(prior,priorRevision); await this.api.logout(prior); }
      if(epoch!==this.epoch) return;
      const result = await this.api.login(identity);
      if (epoch !== this.epoch) { await this.api.logout(result.session).catch(()=>{}); return; }
      // A newer deep link arriving while sign-in was in flight supersedes the older typed target.
      const target=this.state.pending;
      this.session = result.session; this.pushRevision = 0;
      this.change({phase:'signed-in',user:result.user,pending:null,message:'Тестовый вход выполнен.'});
      if (target) await this.navigate(target);
    } catch { if(epoch===this.epoch) this.change({...initial(),message:'Тестовый вход не подтверждён.'}); }
  }

  async logout(): Promise<void> {
    const ref = this.session, revision = this.pushRevision;
    const epoch=++this.epoch; this.navigation++; this.pushRevision++; this.session=null;
    this.change({...initial(),message:'Локальный сеанс и данные очищены.'});
    if (!ref) return;
    let failed=false;
    try { await this.api.revokeFakePush(ref,revision); } catch { failed=true; }
    try { await this.api.logout(ref); } catch { failed=true; }
    if (this.epoch===epoch && failed) this.change({message:'Локальный выход выполнен; удалённый отзыв не подтверждён.'});
  }

  async openLink(raw: unknown): Promise<void> {
    const target=parsePrototypeLink(raw);
    if (!target) { this.change({pending:null,message:'Ссылка не относится к разрешённым тестовым экранам.'});return; }
    await this.navigate(target);
  }

  async navigate(target: Target): Promise<void> {
    const ref=this.session, epoch=this.epoch, step=++this.navigation;
    if (!ref || this.state.phase !== 'signed-in') {
      this.change({pending:target,order:null,unreadCount:null,message:'После тестового входа проверим право на экран.'});return;
    }
    this.change({pending:null,order:null,unreadCount:null,screen:'account',message:'Проверяем доступ…'});
    try {
      if (target.type==='order') {
        const order=await this.api.order(ref,target.id);
        if(this.current(epoch,ref)&&step===this.navigation) this.change({screen:'order',order,message:'Тестовый заказ подтверждён серверной моделью.'});
      } else if(target.type==='notifications') {
        const result=await this.api.notifications(ref);
        if(this.current(epoch,ref)&&step===this.navigation) this.change({screen:'notifications',unreadCount:result.unread_count,message:'Тестовая сводка подтверждена.'});
      } else if(this.current(epoch,ref)&&step===this.navigation) this.change({screen:'account',message:''});
    } catch { if(this.current(epoch,ref)&&step===this.navigation) this.change({screen:'account',order:null,unreadCount:null,message:'Экран недоступен для текущего тестового аккаунта.'}); }
  }

  async setFakePushConsent(enabled: boolean): Promise<void> {
    const ref=this.session, epoch=this.epoch;
    if(!ref||this.state.phase!=='signed-in') return;
    if(enabled&&this.state.push!=='off') return; // explicit idempotent opt-in
    const previous=this.pushRevision, revision=++this.pushRevision;
    this.change({push:enabled?'pending':'off',message:enabled?'Регистрируем только синтетическую привязку…':'Тестовая подписка отключена.'});
    try {
      if(enabled) {
        await this.api.registerFakePush(ref,revision);
        if(!this.current(epoch,ref)||revision!==this.pushRevision) { await this.api.revokeFakePush(ref,revision).catch(()=>{});return; }
        this.change({push:'on',message:'Синтетическая привязка создана. Реальный push не подключён.'});
      } else { await this.api.revokeFakePush(ref,previous); }
    } catch { if(this.current(epoch,ref)&&revision===this.pushRevision) this.change({push:'off',message:'Тестовая привязка не подтверждена.'}); }
  }
}
