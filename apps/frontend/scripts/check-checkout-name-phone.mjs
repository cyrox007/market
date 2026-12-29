import { pathToFileURL } from 'node:url';
import { resolve } from 'node:path';
const { chromium } = await import(pathToFileURL(resolve(process.env.PLAYWRIGHT_MODULE)));
import {spawn} from 'node:child_process';
import assert from 'node:assert/strict';
import { mkdirSync, writeFileSync } from 'node:fs';
const output=resolve(process.env.NAME_PHONE_EVIDENCE_DIR ?? 'name-phone-evidence');
mkdirSync(output,{recursive:true});
const url='http://127.0.0.1:19578';
const server=spawn('npm',['run','dev','--workspace=apps/frontend','--','--host','127.0.0.1','--port','19578','--strictPort'],{stdio:'ignore',detached:true,env:{...process.env,VITE_API_BASE_URL:'http://127.0.0.1:19578/api/v1'}});
let b;
try {
 for(let i=0;i<60;i++){try{if((await fetch(url)).ok)break;}catch{}await new Promise(r=>setTimeout(r,500));}
 b=await chromium.launch({headless:true,args:['--no-sandbox']});
 const results=[];
 for(const width of [390,1440]){
 const page=await b.newPage({viewport:{width,height:900}});
 await page.route('**/*',async route=>{
 const u=new URL(route.request().url());
 if(u.origin!==url)return route.abort();
 if(!u.pathname.startsWith('/api/'))return route.continue();
 if(route.request().method()!=='GET')return route.abort();
 if(u.pathname.endsWith('/contact'))return route.fulfill({json:{contact:{company_name:'Fixture',primary_phone:'8 (800) 222-85-86',phones_configured:true,emails_configured:true,phones:[],emails:[],social_networks:[],working_hours:[]}}});
 return route.fulfill({json:{}});
 });
 await page.goto(url+'/__checkout-preview');
 const fields=['Фамилия','Имя','Отчество'];
 for(const field of fields){const input=page.getByLabel(field,{exact:true});await input.fill('Иван/12😀');assert.equal(await input.getAttribute('aria-invalid'),'true');}
 assert.equal(await page.getByText('Используйте только буквы, пробелы, дефис или апостроф.',{exact:true}).count(),3);
 await page.screenshot({path:resolve(output,'invalid-'+width+'.png')});
 for(const [i,field] of fields.entries()){const input=page.getByLabel(field,{exact:true});await input.fill(['Дюпон-Смирнова','Anne-Marie','O’Connor'][i]);assert.equal(await input.getAttribute('aria-invalid'),null);}
 await page.screenshot({path:resolve(output,'valid-'+width+'.png')});
 // Contacts page uses real shared display resolver from fixture-backed global settings.
 await page.goto(url+'/contacts');
 const contact=page.getByRole('link',{name:'8 800 222 85 86',exact:true}).first();
 await contact.waitFor({timeout:15000});assert.equal(await contact.getAttribute('href'),'tel:+78002228586');
 await page.screenshot({path:resolve(output,'phone-'+width+'.png')});
 results.push({width,invalidFields:3,validFields:3,phone:await contact.innerText(),href:await contact.getAttribute('href')});
 await page.close();
 }
 writeFileSync(resolve(output,'results.json'),JSON.stringify(results,null,2));
 console.log('CHECKOUT_NAME_PHONE_BROWSER_PASS '+JSON.stringify(results));
}finally{await b?.close();try{process.kill(-server.pid,'SIGTERM')}catch{}}
