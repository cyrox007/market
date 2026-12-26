import test from 'node:test';
import assert from 'node:assert/strict';
import { FixtureApi, FixtureDenied, ProofController, parsePrototypeLink, type FixtureSession, type Order, type Login, type FixtureIdentity } from '../src/prototype.ts';

const mine='market-prototype://orders/101';
const other='https://market-prototype.example.test/orders/202';
const defer=<T>()=>{let resolve!:(value:T)=>void;const promise=new Promise<T>(r=>{resolve=r;});return {promise,resolve};};

test('deep links accept only the synthetic app/host and typed screens',()=>{
  assert.deepEqual(parsePrototypeLink(mine),{type:'order',id:101});
  assert.deepEqual(parsePrototypeLink(other),{type:'order',id:202});
  assert.deepEqual(parsePrototypeLink('market-prototype://notifications'),{type:'notifications'});
  assert.deepEqual(parsePrototypeLink('market-prototype://account'),{type:'account'});
  for(const raw of ['market-prototype://orders/0','market-prototype://orders/001','market-prototype://orders/9007199254740999','market-prototype://orders/101?token=synthetic','market-prototype://orders/101#access=synthetic','https://foreign.example.test/orders/101','https://market-prototype.example.test.evil.test/orders/101','https://market-prototype.example.test@foreign.example.test/orders/101','http://market-prototype.example.test/orders/101','market-prototype://offer/synthetic','market-prototype://office/orders/101','market-prototype://orders/%31','market-prototype://orders/101/extra',null])assert.equal(parsePrototypeLink(raw),null);
});

test('cold link waits for login, then verifies owned order against fixture server',async()=>{
  const api=new FixtureApi(),c=new ProofController(api); await c.openLink(mine);
  assert.equal(c.getSnapshot().phase,'signed-out');assert.deepEqual(c.getSnapshot().pending,{type:'order',id:101});assert.equal(c.getSnapshot().order,null);
  await c.login('first');assert.equal(c.getSnapshot().order?.number,'DEMO-101');assert.equal(c.getSnapshot().pending,null);
  await c.openLink(other);assert.equal(c.getSnapshot().order,null);assert.equal(c.getSnapshot().screen,'account');assert.match(c.getSnapshot().message,/недоступен/);
  await c.openLink('market-prototype://notifications');assert.equal(c.getSnapshot().unreadCount,2);
  await c.logout();assert.equal(c.getSnapshot().user,null);assert.equal(c.getSnapshot().unreadCount,null);assert.equal(c.getSnapshot().order,null);assert.equal(c.getSnapshot().pending,null);
  await c.login('second');await c.openLink(mine);assert.equal(c.getSnapshot().order,null);await c.openLink(other);assert.equal(c.getSnapshot().order?.number,'DEMO-202');
});

test('explicit fake push consent, idempotency, revoke and switching accounts',async()=>{
  const api=new FixtureApi(),c=new ProofController(api);await c.setFakePushConsent(true);assert.equal(api.fakeActiveRegistrations,0);
  await c.login('first');assert.equal(c.getSnapshot().push,'off');await c.setFakePushConsent(true);await c.setFakePushConsent(true);
  assert.equal(c.getSnapshot().push,'on');assert.equal(api.fakeActiveRegistrations,1);
  await c.setFakePushConsent(false);assert.equal(c.getSnapshot().push,'off');assert.equal(api.fakeActiveRegistrations,0);
  await c.setFakePushConsent(true);await c.login('second');assert.equal(api.fakeActiveRegistrations,0);assert.equal(c.getSnapshot().push,'off');
  await c.setFakePushConsent(true);await c.logout();assert.equal(api.fakeActiveRegistrations,0);assert.equal(c.getSnapshot().push,'off');
});

test('late order result after account switch cannot render old account data',async()=>{
  class SlowApi extends FixtureApi { readonly result=defer<Order>(); override async order(session:FixtureSession,id:number):Promise<Order>{const fresh=await super.order(session,id);if(id===101)return this.result.promise;return fresh;} }
  const api=new SlowApi(),c=new ProofController(api);await c.login('first');const old=c.openLink(mine);
  await c.login('second');await c.openLink(other);api.result.resolve({id:101,number:'DEMO-101',status:'old'});await old;
  assert.equal(c.getSnapshot().user?.id,2);assert.equal(c.getSnapshot().order?.number,'DEMO-202');
});

test('late login after logout is revoked and cannot restore a session',async()=>{
  class SlowLogin extends FixtureApi { readonly result=defer<Login>(); released:Login|null=null; override async login(identity:FixtureIdentity){this.released=await super.login(identity);return this.result.promise;} }
  const api=new SlowLogin(),c=new ProofController(api);const pending=c.login('first');await Promise.resolve();await c.logout();assert(api.released);api.result.resolve(api.released);await pending;
  assert.equal(c.getSnapshot().phase,'signed-out');assert.equal(c.getSnapshot().user,null);await assert.rejects(api.order(api.released.session,101),FixtureDenied);
});

test('logout during delayed fake registration removes old binding, never enables new identity',async()=>{
  class SlowPush extends FixtureApi { readonly response=defer<void>(); override async registerFakePush(session:FixtureSession,revision:number){await super.registerFakePush(session,revision);return this.response.promise;} }
  const api=new SlowPush(),c=new ProofController(api);await c.login('first');const pending=c.setFakePushConsent(true);await Promise.resolve();await c.logout();await c.login('second');api.response.resolve();await pending;
  assert.equal(c.getSnapshot().user?.id,2);assert.equal(c.getSnapshot().push,'off');assert.equal(api.fakeActiveRegistrations,0);
});

test('remote revocation failure still clears local user, target, notification count and consent',async()=>{
  class FailedLogout extends FixtureApi { override async logout(){throw new Error('synthetic unavailable');} }
  const c=new ProofController(new FailedLogout());await c.login('first');await c.openLink(mine);await c.setFakePushConsent(true);await c.logout();
  const s=c.getSnapshot();assert.equal(s.user,null);assert.equal(s.order,null);assert.equal(s.unreadCount,null);assert.equal(s.push,'off');assert.match(s.message,/не подтверждён/);
});


test('new deep link during login replaces pending target, and invalid link clears stale pending target',async()=>{
  class SlowLogin extends FixtureApi { readonly result=defer<Login>(); released:Login|null=null; override async login(identity:FixtureIdentity){this.released=await super.login(identity);return this.result.promise;} }
  const api=new SlowLogin(),c=new ProofController(api);await c.openLink(other);const sign=c.login('first');await Promise.resolve();
  await c.openLink(mine);assert(api.released);api.result.resolve(api.released);await sign;assert.equal(c.getSnapshot().order?.number,'DEMO-101');
  await c.logout();await c.openLink(other);await c.openLink('https://foreign.example.test/orders/202');assert.equal(c.getSnapshot().pending,null);
});

test('later account switch wins even if prior session revocation was delayed',async()=>{
  class SlowRevoke extends FixtureApi { readonly release=defer<void>(); delay=false; override async revokeFakePush(ref:FixtureSession,rev:number){if(this.delay)await this.release.promise;await super.revokeFakePush(ref,rev);} }
  const api=new SlowRevoke(),c=new ProofController(api);await c.login('first');await c.setFakePushConsent(true);api.delay=true;
  const old=c.login('first');await Promise.resolve();await c.login('second');api.release.resolve();await old;
  assert.equal(c.getSnapshot().user?.id,2);assert.equal(c.getSnapshot().push,'off');assert.equal(api.fakeActiveRegistrations,0);
});
