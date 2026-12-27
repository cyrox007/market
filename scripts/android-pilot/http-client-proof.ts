import assert from 'node:assert/strict';
import fs from 'node:fs';
import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import {PilotController} from '../../prototypes/mobile-market/src/pilot/controller.ts';
import {HttpPilotApi,ApiFailure} from '../../prototypes/mobile-market/src/pilot/client.ts';
const dir=process.env.MARKET_ANDROID_PILOT_FIXTURE_DIR;
const password=process.env.MARKET_ANDROID_PILOT_FIXTURE_PASSWORD;
assert(dir&&password&&process.env.APP_ENV==='testing'&&dir.split('/').pop()?.startsWith('market-android-pilot-'));
const fixture=JSON.parse(fs.readFileSync(dir+'/fixture.json','utf8'));
const api=new HttpPilotApi(fetch,true);
const a=await api.login('android-pilot-a@example.test',password);
assert.equal(a.user.id,fixture.A.user_id);
let orders=await api.orders(a.token,1);assert.deepEqual(orders.data.map(o=>o.id),[fixture.A.order_id]);
let detail=await api.order(a.token,String(fixture.A.order_id));assert.equal(detail.order.items[0].name,fixture.A.item_name);
await assert.rejects(api.order(a.token,String(fixture.B.order_id)),(e:unknown)=>e instanceof ApiFailure&&e.status===404);
const notifications=await api.notifications(a.token);assert.equal(notifications.data[0].id,fixture.A.notification_id);
assert.equal((await api.summary(a.token)).unread_count,1);assert.equal((await api.read(a.token,fixture.A.notification_id,true)).unread_count,0);
assert.equal((await api.settings(a.token)).settings.email_order_notifications,true);assert.equal((await api.updateSettings(a.token,false)).settings.email_order_notifications,false);
await api.logout(a.token);await assert.rejects(api.orders(a.token,1),(e:unknown)=>e instanceof ApiFailure&&e.status===401);
const b=await api.login('android-pilot-b@example.test',password);orders=await api.orders(b.token,1);assert.deepEqual(orders.data.map(o=>o.id),[fixture.B.order_id]);detail=await api.order(b.token,String(fixture.B.order_id));assert.equal(detail.order.items[0].name,fixture.B.item_name);await api.logout(b.token);
// The same actual native controller must revalidate after backgrounding,
// with data scrubbed before any request and revoked B cleared without user action.
const controller=new PilotController(api);
await controller.login('android-pilot-b@example.test',password);
assert.equal(controller.getSnapshot().user?.id,fixture.B.user_id);
await controller.navigate({type:'order',id:String(fixture.B.order_id)});
controller.suspend();
assert.equal(controller.getSnapshot().locked,true);assert.equal(controller.getSnapshot().user,null);assert.equal(controller.getSnapshot().detail,null);
await controller.resume();assert.equal(controller.getSnapshot().detail?.items[0].name,fixture.B.item_name);
controller.suspend();
const fault=dir+'/resume-me-offline';
fs.writeFileSync(fault,'1',{mode:0o600});
try{
  await controller.resume();
  assert.equal(controller.getSnapshot().locked,true);assert.equal(controller.getSnapshot().user,null);assert.equal(controller.getSnapshot().detail,null);
  assert.match(controller.getSnapshot().error??'',/Не удалось проверить соединение/);
  assert(fs.readFileSync(dir+'/resume-me-probes.log','utf8').split('\n').includes('offline'));
}finally{fs.unlinkSync(fault);}
await controller.resume();assert.equal(controller.getSnapshot().detail?.items[0].name,fixture.B.item_name);
console.log('ANDROID_PILOT_REAL_TLS_RESUME_OFFLINE_RECOVERY_PASS');
controller.suspend();
execFileSync('php',['tests/Manual/AndroidPilotFixture.php','expire-b'],{cwd:fileURLToPath(new URL('../../services/backend/',import.meta.url)),stdio:'ignore'});
await controller.resume();
assert.equal(controller.getSnapshot().user,null);assert.equal(controller.getSnapshot().locked,false);assert.equal(controller.getSnapshot().detail,null);assert.match(controller.getSnapshot().error??'',/Сессия завершена/);
console.log('ANDROID_PILOT_REAL_TLS_RESUME_PASS');
console.log('ANDROID_PILOT_REAL_TLS_CLIENT_PASS');
