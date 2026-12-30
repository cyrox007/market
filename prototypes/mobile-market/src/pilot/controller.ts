import {ApiFailure,parsePilotLink,type Notification,type Order,type PilotApi,type Session,type Target,type User} from './client.ts';
export type State={user:User|null;target:Target;locked:boolean;busy:boolean;error:string|null;orders:Order[];page:number;lastPage:number;detail:Order|null;notifications:Notification[];cursor:string|null;unread:number|null;emailPreference:boolean|null;pending:boolean};
const clean=():State=>({user:null,target:{type:'orders'},locked:false,busy:false,error:null,orders:[],page:1,lastPage:1,detail:null,notifications:[],cursor:null,unread:null,emailPreference:null,pending:false});
export class PilotController {
  private state=clean();private session:Session|null=null;private generation=0;private operation=0;private foreground=true;private pending:Target|null=null;private listeners=new Set<()=>void>();private timer:ReturnType<typeof setTimeout>|null=null;
  private readonly api:PilotApi;private readonly now:()=>number;
  constructor(api:PilotApi,now=Date.now){this.api=api;this.now=now;}
  getSnapshot=()=>this.state;
  subscribe=(fn:()=>void)=>{this.listeners.add(fn);return()=>{this.listeners.delete(fn);};};
  private set(patch:Partial<State>){this.state={...this.state,...patch};this.listeners.forEach(fn=>fn());}
  private clear(message:string|null=null){this.generation++;this.operation++;this.session=null;if(this.timer!==null)clearTimeout(this.timer);this.timer=null;this.state={...clean(),error:message};this.pending=null;this.listeners.forEach(fn=>fn());}
  checkExpiry=()=>{if(this.session&&Date.parse(this.session.expires_at)<=this.now()){this.clear('Сессия истекла. Войдите снова.');return false;}return this.session!==null;};
  private active(g:number,op?:number){return this.foreground&&this.generation===g&&(op===undefined||this.operation===op)&&this.checkExpiry();}
  private error(error:unknown,g:number,op:number){if(!this.active(g,op))return;const status=error instanceof ApiFailure?error.status:503;if(status===401){this.clear('Сессия завершена. Войдите снова.');return;}this.set({busy:false,error:status===404?'Заказ недоступен.':status===403?'Доступ недоступен.':status===429?'Слишком много запросов. Повторите позднее.':'Не удалось загрузить данные. Повторите попытку.'});}
  async login(email:string,password:string){if(!this.foreground||this.state.busy||this.session)return;const g=++this.generation;this.set({busy:true,error:null});try{
    const session=await this.api.login(email.trim(),password);
    if(g!==this.generation){await this.api.logout(session.token).catch(()=>{});return;}
    if(!this.foreground){this.session=session;await this.logout();return;}
    if(Date.parse(session.expires_at)<=this.now()){await this.api.logout(session.token).catch(()=>{});this.clear('Сессия истекла. Войдите снова.');return;}
    this.session=session;this.timer=setTimeout(()=>{if(this.generation===g)this.checkExpiry();},Math.max(0,Date.parse(session.expires_at)-this.now()+20));const target=this.pending??{type:'orders'};this.pending=null;
    this.set({...clean(),user:session.user,target});await this.navigate(target);
  }catch(error){if(g===this.generation){const status=error instanceof ApiFailure?error.status:503;this.set({busy:false,error:status===422?'Неверные данные или вход недоступен.':status===429?'Повторите вход позднее.':status===403||status===404?'Пилотный вход недоступен.':'Нет соединения. Повторите вход.'});}}}
  /** A backgrounded screen is not evidence that the remote credential is still valid. */
  suspend=()=>{
    if(!this.foreground)return;
    this.foreground=false;
    if(!this.session)return;
    this.operation++;
    const target=this.state.target;
    this.set({...clean(),target,locked:true});
  };
  /** Revalidate the existing memory-only session, without replaying any write. */
  resume=async()=>{
    this.foreground=true;
    if(!this.checkExpiry()||!this.session||!this.state.locked||this.state.busy)return;
    const session=this.session,g=this.generation,op=++this.operation;
    this.set({busy:true,error:null});
    try{
      const {user}=await this.api.me(session.token);
      if(!this.active(g,op))return;
      if(user.id!==session.user.id){this.clear('Сессия завершена. Войдите снова.');return;}
      this.session={...session,user};
      const target=this.state.target;
      this.set({...clean(),user,target,busy:true});
      await this.navigate(target);
    }catch(error){
      if(!this.active(g,op))return;
      const status=error instanceof ApiFailure?error.status:503;
      if(status===401||status===403||status===404){this.clear('Сессия завершена. Войдите снова.');return;}
      this.set({busy:false,error:'Не удалось проверить соединение и сессию. Повторите попытку.'});
    }
  };
  async logout(){const token=this.session?.token;this.clear();const g=this.generation;if(token){this.set({busy:true});try{await this.api.logout(token);}catch(error){if(g===this.generation&&!(error instanceof ApiFailure&&error.status===401))this.set({error:'Данные очищены. Отзыв сессии сервером не подтверждён.'});}finally{if(g===this.generation)this.set({busy:false});}}}
  async openLink(raw:unknown){const target=parsePilotLink(raw);if(!target){this.pending=null;this.set({error:'Ссылка не относится к доступным экранам.',pending:false});return;}if(!this.checkExpiry()){this.pending=target;this.set({pending:true,error:null});return;}if(this.state.locked||!this.foreground){this.set({target,error:null});return;}await this.navigate(target);}
  async navigate(target:Target,append=false){if(!this.foreground||this.state.locked||!this.checkExpiry()||!this.session)return;const token=this.session.token,g=this.generation,op=++this.operation;const previous=this.state;this.set({target,busy:true,error:null,...(!append?{orders:[],detail:null,notifications:[],cursor:null,emailPreference:null,page:1,lastPage:1}:{})});try{
    if(target.type==='orders'){const page=append?previous.page+1:1;const result=await this.api.orders(token,page);if(this.active(g,op))this.set({orders:append?[...previous.orders,...result.data]:result.data,page:result.meta.current_page,lastPage:result.meta.last_page});}
    else if(target.type==='order'){const result=await this.api.order(token,target.id);if(this.active(g,op))this.set({detail:result.order});}
    else if(target.type==='notifications'){const result=await this.api.notifications(token,append?previous.cursor??undefined:undefined);if(this.active(g,op))this.set({notifications:append?[...previous.notifications,...result.data]:result.data,cursor:result.meta.next_cursor});}
    else{const result=await this.api.settings(token);if(this.active(g,op))this.set({emailPreference:result.settings.email_order_notifications});}
    if(this.active(g,op)){this.set({busy:false});try{const summary=await this.api.summary(token);if(this.active(g,op))this.set({unread:summary.unread_count});}catch(error){if(error instanceof ApiFailure&&error.status===401)this.error(error,g,op);}}
  }catch(error){this.error(error,g,op);}}
  async more(){if(!this.foreground||this.state.locked||this.state.busy)return;const t=this.state.target;if((t.type==='orders'&&this.state.page<this.state.lastPage)||(t.type==='notifications'&&this.state.cursor))await this.navigate(t,true);}
  async mark(id:string,read:boolean){if(!this.foreground||this.state.locked||!this.checkExpiry()||!this.session||this.state.busy||this.state.target.type!=='notifications')return;const token=this.session.token,g=this.generation,op=++this.operation;this.set({busy:true,error:null});try{const result=await this.api.read(token,id,read);if(this.active(g,op))this.set({notifications:this.state.notifications.map(n=>n.id===result.id?{...n,read_at:result.read_at}:n),unread:result.unread_count,busy:false});}catch(error){this.error(error,g,op);}}
  async setEmailPreference(value:boolean){if(!this.foreground||this.state.locked||!this.checkExpiry()||!this.session||this.state.busy||this.state.target.type!=='settings')return;const g=this.generation,op=++this.operation;this.set({busy:true,error:null});try{const result=await this.api.updateSettings(this.session.token,value);if(this.active(g,op))this.set({emailPreference:result.settings.email_order_notifications,busy:false});}catch(error){this.error(error,g,op);}}
}
