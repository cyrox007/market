// Sealed test-only TLS termination. No external targets, redirects, access logs or cookies.
import https from 'node:https';
import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
const dir=process.env.MARKET_ANDROID_PILOT_FIXTURE_DIR;
if(!dir||!path.basename(dir).startsWith('market-android-pilot-')||fs.realpathSync(dir)!==dir||process.env.APP_ENV!=='testing')throw Error('Dedicated pilot fixture required');
const routes=/^\/api\/v1\/native-pilot\/(?:login|logout|me|orders(?:\/[1-9][0-9]*)?|notifications(?:\/summary|\/[1-9][0-9]*\/read)?|settings)$/;
const server=https.createServer({key:fs.readFileSync(path.join(dir,'server.key')),cert:fs.readFileSync(path.join(dir,'server.pem')),minVersion:'TLSv1.2'},(req,res)=>{
 const deny=(status)=>{if(!res.headersSent)res.writeHead(status,{'Content-Type':'application/json','Cache-Control':'no-store'});res.end('{}');};
 let url;try{url=new URL(req.url,'https://localhost:8765');}catch{return deny(400);}
 if(url.origin!=='https://localhost:8765'||!routes.test(url.pathname)||!['GET','POST','PUT'].includes(req.method)||req.headers.cookie||req.headers.host!=='localhost:8765')return deny(403);
 // Fixture-only failure of the real TLS transport, even on an already
 // pooled Android connection. Fixed event categories only; no token, UID or payload.
 if(url.pathname==='/api/v1/native-pilot/me'&&req.method==='GET'&&req.headers.authorization){
  const disconnected=fs.existsSync(path.join(dir,'resume-me-offline'));
  fs.appendFileSync(path.join(dir,'resume-me-probes.log'),disconnected?'offline\n':'attempt\n',{mode:0o600});
  if(disconnected){req.socket.destroy();return;}
 }
 let buffers=[],bytes=0;
 req.on('data',chunk=>{bytes+=chunk.length;if(bytes>16384){deny(413);req.destroy();}else buffers.push(chunk);});
 req.on('end',()=>{if(bytes>16384)return;const body=Buffer.concat(buffers);const upstream=http.request({hostname:'127.0.0.1',port:8766,path:url.pathname+url.search,method:req.method,headers:{Host:'localhost:8766',Accept:'application/json',...(req.headers.authorization?{Authorization:req.headers.authorization}:{}),...(body.length?{'Content-Type':'application/json','Content-Length':body.length}:{})},timeout:15000},up=>{
  if(up.statusCode>=300&&up.statusCode<400||up.headers['set-cookie']||!String(up.headers['content-type']).includes('application/json')){up.resume();return deny(502);}
  res.writeHead(up.statusCode,{'Content-Type':'application/json','Cache-Control':'private, no-store'});up.pipe(res);
 });upstream.on('timeout',()=>upstream.destroy());upstream.on('error',()=>deny(503));upstream.end(body);});
});
server.listen(8765,'127.0.0.1',()=>console.log('ANDROID_PILOT_TLS_READY'));
