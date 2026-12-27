import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';
const source=readFileSync(new URL('../../resources/js/staff-push-worker.js',import.meta.url),'utf8');

test('staff scope shows neutral payload only and opens fixed local admin route', async () => {
    const handlers=new Map(), shown=[], urls=[];
    const self={
        location:{origin:'https://market.example.test'},
        addEventListener:(name,handler)=>handlers.set(name,handler),
        registration:{showNotification:(title,options)=>shown.push({title,options})},
        clients:{openWindow:url=>urls.push(url)},
    };
    runInNewContext(source,{self,URL,encodeURIComponent});
    assert.deepEqual([...handlers.keys()],['push','notificationclick','pushsubscriptionchange']);
    let promises=[];
    const waitUntil=promise=>promises.push(promise);
    handlers.get('push')({data:{json:()=>({v:1,action:'opaque==',title:'private',body:'private'})},waitUntil});
    await Promise.all(promises);
    assert.equal(shown.length,1);
    assert.equal(shown[0].options.body,'Есть новое служебное уведомление. Откройте админку.');
    assert.equal(shown[0].options.data.action,'opaque==');
    assert.ok(!JSON.stringify(shown).includes('private'));
    handlers.get('push')({data:{json:()=>({v:1,action:'https://outside.example.test'})},waitUntil});
    assert.equal(shown.length,1);
    let closed=0;
    handlers.get('notificationclick')({notification:{close:()=>closed++,data:{action:'opaque=='}},waitUntil});
    handlers.get('notificationclick')({notification:{close:()=>closed++,data:{action:'https://outside.example.test'}},waitUntil});
    assert.equal(closed,2);
    assert.deepEqual(urls,['https://market.example.test/office/staff-notification-preferences#staff-push=opaque%3D%3D']);
    let retired=0;
    handlers.get('pushsubscriptionchange')({newSubscription:{unsubscribe:()=>retired++},waitUntil});
    assert.equal(retired,1);
});

test('admin opt-in is explicit and uses only its own worker, revocation is independent', async () => {
    const script=readFileSync(new URL('../../resources/js/staff-web-push.js',import.meta.url),'utf8');
    const origin='https://market.example.test', actions=['subscribe','revoke','all'];
    const buttons=actions.map(action=>({dataset:{pushAction:action},addEventListener:(_,handler)=>{handlers[action]=handler;}}));
    const handlers={}, text={textContent:''}, calls=[], registrations=[];
    let prompts=0, subscribed=false, unsubscriptions=0;
    const publicKey=Buffer.alloc(65,7).toString('base64url');
    const sub={toJSON:()=>({endpoint:'synthetic',keys:{p256dh:'fake',auth:'fake'}}),unsubscribe:async()=>{unsubscriptions++; subscribed=false;}};
    const registration={
        scope:origin+'/office/', active:{scriptURL:origin+'/office/staff-push-worker.js'},
        pushManager:{getSubscription:async()=>subscribed?sub:null,subscribe:async()=>{subscribed=true;return sub;}},
    };
    const root={dataset:{url:'/office/staff-notifications/push',resolve:'/office/staff-notifications/push/resolve'},isConnected:true,
        querySelector:()=>text,querySelectorAll:()=>buttons};
    const document={readyState:'complete',querySelectorAll:()=>[root],querySelector:()=>({content:'synthetic-csrf'}),addEventListener:()=>{}};
    const notification={permission:'prompt',requestPermission:async()=>{prompts++;notification.permission='granted';return 'granted';}};
    let registered=false;
    const serviceWorker={
        getRegistration:async()=>registered?registration:{scope:origin+'/',active:{scriptURL:origin+'/market-sw.js'}},
        register:async(url,options)=>{registrations.push([url,options.scope]);registered=true;return registration;},
    };
    let serverSubscribed=false;
    const fetch=async(url,options)=>{
        calls.push([url,options.method,options.body]);
        if(options.method==='POST') serverSubscribed=true;
        if(options.method==='DELETE') serverSubscribed=false;
        return {ok:true,json:async()=>({enabled:true,subscribed:serverSubscribed,public_key:publicKey,scope:'opaque',owner_id:1})};
    };
    const context={window:{isSecureContext:true,Notification:notification,PushManager:{}},Notification:notification,navigator:{serviceWorker},
        location:{origin,hash:''},document,fetch,Uint8Array,atob,setTimeout};
    runInNewContext(script,context);
    await new Promise(resolve=>setImmediate(resolve));
    assert.equal(prompts,0);
    assert.deepEqual(calls.map(call=>call[1]),['GET']);
    assert.equal(registrations.length,0);
    await handlers.subscribe();
    assert.equal(prompts,1);
    assert.deepEqual(registrations,[[origin+'/office/staff-push-worker.js','/office/']]);
    assert.deepEqual(calls.map(call=>call[1]),['GET','POST','GET']);
    assert.equal(JSON.parse(calls[1][2]).owner_id,1);
    assert.equal(serverSubscribed,true);
    await handlers.revoke();
    assert.deepEqual(calls.map(call=>call[1]),['GET','POST','GET','DELETE','GET']);
    assert.equal(JSON.parse(calls[3][2]).all,false);
    assert.equal(unsubscriptions,1);
    assert.equal(serverSubscribed,false);
});
