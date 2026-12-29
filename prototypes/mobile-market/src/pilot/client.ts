/** Native technical pilot. The only configured origin is a sealed local HTTPS fixture. */
export const PILOT_ORIGIN = 'https://localhost:8765';
export const PILOT_ENABLED = process.env.EXPO_PUBLIC_MARKET_ANDROID_PILOT_BUILD === '1' && process.env.EXPO_PUBLIC_MARKET_ANDROID_PILOT_ORIGIN === PILOT_ORIGIN;
export type User = {id:number;name:string;email:string};
export type Item = {id:number;name:string;quantity:number;price:number;total:number};
export type Order = {id:number;number:string;status_label:string;total:number;created_at:string|null;items:Item[];presentation:{status:{label:string};payment:{label:string};progress:{code:string;label:string;state:string;occurred_at:string|null}[]}};
export type Notification = {id:string;title:string;body:string;read_at:string|null;created_at:string;target:{type:string;id:string;web_path?:string}|null};
export type Target = {type:'orders'|'notifications'|'settings'}|{type:'order';id:string};
export type Session = {token:string;expires_at:string;user:User};
export class ApiFailure extends Error {readonly status:number;constructor(status:number){super('Market request failed');this.status=status;}}
export function parsePilotLink(raw:unknown):Target|null {
  if(typeof raw!=='string'||raw.length>160)return null;
  const match=/^market-pilot:\/\/(orders(?:\/([1-9][0-9]{0,14}))?|notifications|settings)$/.exec(raw);
  return !match?null:match[2]?{type:'order',id:match[2]}:{type:match[1] as 'orders'|'notifications'|'settings'};
}
function validId(id:string){if(!/^[1-9][0-9]{0,19}$/.test(id))throw new ApiFailure(422);return id;}
export interface PilotApi {
  login(email:string,password:string):Promise<Session>;
  logout(token:string):Promise<void>;
  me(token:string):Promise<{user:User}>;
  orders(token:string,page:number):Promise<{data:Order[];meta:{current_page:number;last_page:number}}>;
  order(token:string,id:string):Promise<{order:Order}>;
  notifications(token:string,cursor?:string):Promise<{data:Notification[];meta:{next_cursor:string|null;has_more:boolean}}>;
  summary(token:string):Promise<{unread_count:number}>;
  read(token:string,id:string,read:boolean):Promise<{id:string;read_at:string|null;unread_count:number}>;
  settings(token:string):Promise<{settings:{email_order_notifications:boolean}}>;
  updateSettings(token:string,value:boolean):Promise<{settings:{email_order_notifications:boolean}}>;
}
function requireShape(ok:unknown):asserts ok {if(!ok)throw new ApiFailure(503);}
function validUser(user:User){return user&&Number.isSafeInteger(user.id)&&user.id>0&&typeof user.name==='string'&&typeof user.email==='string';}
function validOrder(order:Order){return order&&Number.isSafeInteger(order.id)&&typeof order.number==='string'&&Number.isFinite(order.total)&&Array.isArray(order.items)&&order.items.every(i=>i&&typeof i.name==='string'&&Number.isFinite(i.quantity)&&Number.isFinite(i.price)&&Number.isFinite(i.total))&&typeof order.presentation?.status?.label==='string'&&typeof order.presentation?.payment?.label==='string'&&Array.isArray(order.presentation?.progress)&&order.presentation.progress.every(p=>p&&typeof p.label==='string'&&typeof p.code==='string');}
function validNotification(n:Notification){return n&&typeof n.id==='string'&&typeof n.title==='string'&&typeof n.body==='string'&&(n.read_at===null||typeof n.read_at==='string')&&(n.target===null||(typeof n.target?.type==='string'&&typeof n.target?.id==='string'));}
export class HttpPilotApi implements PilotApi {
  private readonly request:typeof fetch;private readonly enabled:boolean;
  constructor(request:typeof fetch=fetch,enabled=PILOT_ENABLED){this.request=request;this.enabled=enabled;}
  private async call<T>(path:string,method='GET',token?:string,body?:object):Promise<T>{
    if(!this.enabled)throw new ApiFailure(403);
    const controller=new AbortController();const timeout=setTimeout(()=>controller.abort(),12000);
    try{
      const response=await this.request(PILOT_ORIGIN+'/api/v1/native-pilot'+path,{method,headers:{Accept:'application/json',...(body?{'Content-Type':'application/json'}:{}),...(token?{Authorization:`Bearer ${token}`}:{})},body:body?JSON.stringify(body):undefined,credentials:'omit',cache:'no-store',redirect:'error',signal:controller.signal});
      if(response.redirected||(response.url&&!response.url.startsWith(PILOT_ORIGIN+'/api/v1/native-pilot/')))throw new ApiFailure(503);
      if(!response.ok)throw new ApiFailure(response.status);
      return await response.json() as T;
    } catch(error){if(error instanceof ApiFailure)throw error;throw new ApiFailure(503);}
    finally{clearTimeout(timeout);}
  }
  async login(email:string,password:string){const s=await this.call<Session>('/login','POST',undefined,{email,password});if(typeof s.token!=='string'||!s.token||!Number.isFinite(Date.parse(s.expires_at))||!validUser(s.user))throw new ApiFailure(503);return s;}
  async logout(token:string){await this.call('/logout','POST',token);}
  async me(token:string){const r=await this.call<{user:User}>('/me','GET',token);requireShape(validUser(r?.user));return r;}
  async orders(token:string,page:number){const r=await this.call<{data:Order[];meta:{current_page:number;last_page:number}}>('/orders?page='+Math.max(1,Math.trunc(page))+'&per_page=10','GET',token);requireShape(Array.isArray(r?.data)&&r.data.every(validOrder)&&Number.isInteger(r.meta?.current_page)&&Number.isInteger(r.meta?.last_page));return r;}
  async order(token:string,id:string){const r=await this.call<{order:Order}>('/orders/'+validId(id),'GET',token);requireShape(validOrder(r?.order)&&String(r.order.id)===id);return r;}
  async notifications(token:string,cursor?:string){const r=await this.call<{data:Notification[];meta:{next_cursor:string|null;has_more:boolean}}>('/notifications?limit=20'+(cursor?'&cursor='+encodeURIComponent(cursor):''),'GET',token);requireShape(Array.isArray(r?.data)&&r.data.every(validNotification)&&typeof r.meta?.has_more==='boolean'&&(r.meta.next_cursor===null||typeof r.meta.next_cursor==='string'));return r;}
  async summary(token:string){const r=await this.call<{unread_count:number}>('/notifications/summary','GET',token);requireShape(Number.isInteger(r?.unread_count)&&r.unread_count>=0);return r;}
  async read(token:string,id:string,read:boolean){const r=await this.call<{id:string;read_at:string|null;unread_count:number}>('/notifications/'+validId(id)+'/read','PUT',token,{read});requireShape(r?.id===id&&(r.read_at===null||typeof r.read_at==='string')&&Number.isInteger(r.unread_count)&&r.unread_count>=0);return r;}
  async settings(token:string){const r=await this.call<{settings:{email_order_notifications:boolean}}>('/settings','GET',token);requireShape(typeof r?.settings?.email_order_notifications==='boolean');return r;}
  async updateSettings(token:string,value:boolean){const r=await this.call<{settings:{email_order_notifications:boolean}}>('/settings','PUT',token,{email_order_notifications:value});requireShape(typeof r?.settings?.email_order_notifications==='boolean');return r;}
}
