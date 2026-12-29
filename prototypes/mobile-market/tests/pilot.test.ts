import {test} from 'node:test';
import assert from 'node:assert/strict';
import {ApiFailure,HttpPilotApi,parsePilotLink,PILOT_ORIGIN,type PilotApi,type Order,type Session} from '../src/pilot/client.ts';
import {PilotController} from '../src/pilot/controller.ts';
const order:Order={id:101,number:'PILOT-A',status_label:'Принят',total:100,created_at:null,items:[],presentation:{status:{label:'Принят'},payment:{label:'Оплачен'},progress:[]}};
const session=(name='A'):Session=>({token:`synthetic-${name}`,expires_at:new Date(Date.now()+900000).toISOString(),user:{id:name==='A'?1:2,name,email:`${name}@example.test`}});
function mock(overrides:Partial<PilotApi>={}):PilotApi{return {login:async()=>session(),logout:async()=>{},me:async()=>({user:session().user}),orders:async()=>({data:[order],meta:{current_page:1,last_page:1}}),order:async()=>({order}),notifications:async()=>({data:[],meta:{next_cursor:null,has_more:false}}),summary:async()=>({unread_count:0}),read:async()=>({id:'1',read_at:null,unread_count:0}),settings:async()=>({settings:{email_order_notifications:true}}),updateSettings:async(_t,v)=>({settings:{email_order_notifications:v}}),...overrides};}
const deferred=<T,>()=>{let resolve!:(v:T)=>void;const promise=new Promise<T>(r=>resolve=r);return{promise,resolve};};
test('closed pilot fetch, fixed TLS origin and exact route/header contract',async()=>{let calls=0;const api=new HttpPilotApi(async(url,init)=>{calls++;assert.equal(url,PILOT_ORIGIN+'/api/v1/native-pilot/orders/101');assert.equal((init?.headers as Record<string,string>).Authorization,'Bearer synthetic');assert.equal(init?.credentials,'omit');return new Response(JSON.stringify({order}),{status:200});},true);assert.equal((await api.order('synthetic','101')).order.number,'PILOT-A');await assert.rejects(api.order('synthetic','../101'));assert.equal(calls,1);const disabled=new HttpPilotApi(async()=>{throw Error('must not fetch')},false);await assert.rejects(disabled.order('synthetic','101'),ApiFailure);});
test('reject malformed or mismatched order, and ignore untrusted link hosts',async()=>{const api=new HttpPilotApi(async()=>new Response(JSON.stringify({order:{...order,id:202}}),{status:200}),true);await assert.rejects(api.order('synthetic','101'),ApiFailure);assert.equal(parsePilotLink('https://other.example.test/orders/101'),null);assert.equal(parsePilotLink('market-pilot://orders/101?token=x'),null);assert.deepEqual(parsePilotLink('market-pilot://orders/101'),{type:'order',id:'101'});});
test('pending OS link rechecks server after login, logout clears all data; stale response cannot populate another session',async()=>{const late=deferred<{order:Order}>();const seen:string[]=[];let login=0;const c=new PilotController(mock({login:async()=>session(++login===1?'A':'B'),order:async(token)=>{seen.push(token);return late.promise;},logout:async token=>{seen.push(token+'-logout');}}));await c.openLink('market-pilot://orders/101');assert.equal(c.getSnapshot().pending,true);const entering=c.login('a@example.test','synthetic');await new Promise(r=>setTimeout(r,0));assert.equal(c.getSnapshot().target.type,'order');await c.logout();await c.login('b@example.test','synthetic');late.resolve({order});await entering;assert.equal(c.getSnapshot().user?.name,'B');assert.equal(c.getSnapshot().detail,null);assert.deepEqual(seen,['synthetic-A','synthetic-A-logout']);await c.logout();});
test('server 401 clears every private field, local expiry does likewise',async()=>{let now=Date.now();const c=new PilotController(mock({order:async()=>{throw new ApiFailure(401);}}),()=>now);await c.login('a','synthetic');assert.equal(c.getSnapshot().orders.length,1);await c.navigate({type:'order',id:'101'});assert.equal(c.getSnapshot().user,null);assert.deepEqual(c.getSnapshot().orders,[]);await c.login('a','synthetic');now+=1000000;assert.equal(c.checkExpiry(),false);assert.equal(c.getSnapshot().user,null);});
test('failed remote logout clears private UI and does not permit login while revoke is pending',async()=>{const d=deferred<void>();let count=0;const c=new PilotController(mock({login:async()=>{count++;return session();},logout:()=>d.promise.then(()=>{throw new ApiFailure(503);})}));await c.login('a','synthetic');const wait=c.logout();assert.equal(c.getSnapshot().user,null);assert.deepEqual(c.getSnapshot().orders,[]);assert.equal(c.getSnapshot().busy,true);await c.login('b','synthetic');assert.equal(count,1);d.resolve();await wait;assert.match(c.getSnapshot().error??'',/не подтверждён/);});

test('background hides private records and foreground revalidates same session before reloading selected screen',async()=>{
  const validation=deferred<{user:Session['user']}>();const seen:string[]=[];
  const c=new PilotController(mock({me:async token=>{seen.push('me:'+token);return validation.promise;},order:async token=>{seen.push('order:'+token);return {order};}}));
  await c.login('a','synthetic');await c.navigate({type:'order',id:'101'});
  assert.equal(c.getSnapshot().detail?.number,'PILOT-A');c.suspend();
  assert.equal(c.getSnapshot().locked,true);assert.equal(c.getSnapshot().user,null);assert.equal(c.getSnapshot().detail,null);assert.deepEqual(c.getSnapshot().orders,[]);
  const pending=c.resume();assert.deepEqual(seen,['order:synthetic-A','me:synthetic-A']);assert.equal(c.getSnapshot().detail,null);
  validation.resolve({user:session().user});await pending;
  assert.equal(c.getSnapshot().locked,false);assert.equal(c.getSnapshot().user?.name,'A');assert.equal(c.getSnapshot().detail?.number,'PILOT-A');
  assert.deepEqual(seen,['order:synthetic-A','me:synthetic-A','order:synthetic-A']);await c.logout();
});
test('remote revocation detected on resume without opening an order, offline hides data until retry',async()=>{
  let mode='offline',calls=0;
  const c=new PilotController(mock({me:async()=>{if(mode==='offline')throw new ApiFailure(503);if(mode==='revoked')throw new ApiFailure(401);return {user:session().user};},orders:async()=>{calls++;return {data:[order],meta:{current_page:1,last_page:1}};}}));
  await c.login('a','synthetic');c.suspend();await c.resume();
  assert.equal(c.getSnapshot().locked,true);assert.equal(c.getSnapshot().user,null);assert.deepEqual(c.getSnapshot().orders,[]);assert.match(c.getSnapshot().error??'',/соединение/i);assert.equal(calls,1);
  mode='valid';await c.resume();assert.equal(c.getSnapshot().user?.name,'A');assert.equal(calls,2);
  c.suspend();mode='revoked';await c.resume();assert.equal(c.getSnapshot().locked,false);assert.equal(c.getSnapshot().user,null);assert.deepEqual(c.getSnapshot().orders,[]);assert.equal(calls,2);
});

test('late resume reply from A cannot repopulate B, and link while locked waits for validation',async()=>{
  const validation=deferred<{user:Session['user']}>();const seen:string[]=[];let login=0;
  const c=new PilotController(mock({login:async()=>session(++login===1?'A':'B'),me:async()=>validation.promise,
    order:async(token,id)=>{seen.push(token+':'+id);return {order};}}));
  await c.login('a','synthetic');c.suspend();const checking=c.resume();
  await c.openLink('market-pilot://orders/101');assert.deepEqual(seen,[]);assert.equal(c.getSnapshot().detail,null);
  await c.logout();await c.login('b','synthetic');validation.resolve({user:session('A').user});await checking;
  assert.equal(c.getSnapshot().user?.name,'B');assert.equal(c.getSnapshot().detail,null);assert.deepEqual(seen,[]);await c.logout();
});
test('resume owner mismatch or disabled pilot clears session; late writes are never replayed',async()=>{
  const update=deferred<{settings:{email_order_notifications:boolean}}>();let writes=0,mode='valid';
  const c=new PilotController(mock({updateSettings:async()=>{writes++;return update.promise;},me:async()=>{
    if(mode==='disabled')throw new ApiFailure(404);return {user:session(mode==='mismatch'?'B':'A').user};
  }}));
  await c.login('a','synthetic');await c.navigate({type:'settings'});const writing=c.setEmailPreference(false);
  c.suspend();await c.resume();assert.equal(c.getSnapshot().emailPreference,true);
  update.resolve({settings:{email_order_notifications:false}});await writing;assert.equal(writes,1);assert.equal(c.getSnapshot().emailPreference,true);
  c.suspend();mode='mismatch';await c.resume();assert.equal(c.getSnapshot().user,null);assert.equal(c.getSnapshot().emailPreference,null);
  mode='valid';await c.login('a','synthetic');c.suspend();mode='disabled';await c.resume();assert.equal(c.getSnapshot().user,null);
});
test('HTTP me requires exact scoped HTTPS endpoint and validated identity shape',async()=>{
  let calls=0;const api=new HttpPilotApi(async(url,init)=>{calls++;assert.equal(url,PILOT_ORIGIN+'/api/v1/native-pilot/me');
    assert.equal(init?.method,'GET');assert.equal((init?.headers as Record<string,string>).Authorization,'Bearer synthetic');assert.equal(init?.credentials,'omit');
    return new Response(JSON.stringify({user:calls===1?session().user:{id:0,name:'wrong',email:null}}),{status:200});},true);
  assert.equal((await api.me('synthetic')).user.id,1);await assert.rejects(api.me('synthetic'),ApiFailure);
});

test('background during login never presents the session and foreground retry remains possible',async()=>{
  const result=deferred<Session>();let revoked=0,attempt=0;
  const c=new PilotController(mock({login:async()=>++attempt===1?result.promise:session(),logout:async()=>{revoked++;}}));
  const pending=c.login('a','synthetic');c.suspend();result.resolve(session());await pending;
  assert.equal(c.getSnapshot().user,null);assert.deepEqual(c.getSnapshot().orders,[]);assert.equal(revoked,1);
  await c.resume();await c.login('a','synthetic');assert.equal(c.getSnapshot().user?.name,'A');await c.logout();
});

test('link while hidden resumes only after scoped owner check; local expiry sends no validation request',async()=>{
  let now=Date.now(),checks=0;const validation=deferred<{user:Session['user']}>();const seen:string[]=[];
  const c=new PilotController(mock({me:async()=>{checks++;return validation.promise;},order:async(token,id)=>{seen.push(token+':'+id);return {order};}}),()=>now);
  await c.login('a','synthetic');c.suspend();const waiting=c.resume();
  await c.openLink('market-pilot://orders/101');assert.deepEqual(seen,[]);assert.equal(c.getSnapshot().detail,null);
  validation.resolve({user:session().user});await waiting;assert.deepEqual(seen,['synthetic-A:101']);
  c.suspend();now+=1000000;await c.resume();assert.equal(checks,1);assert.equal(c.getSnapshot().user,null);assert.equal(c.getSnapshot().detail,null);
});
