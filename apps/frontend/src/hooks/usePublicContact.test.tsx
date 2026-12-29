import { act,renderHook,waitFor } from '@testing-library/react';
import type { ReactNode } from 'react';
import { describe,expect,it,vi } from 'vitest';
import { SWRConfig } from 'swr';
import { usePublicContact } from './usePublicContact';
import { resolvePublicContact } from '../lib/public-contact';
import type { ContactInfo } from '../lib/api';

const fakes=vi.hoisted(()=>({get:vi.fn()}));
vi.mock('../lib/api',()=>({api:{contact:{get:fakes.get}}}));
const old: ContactInfo={company_name:null,address:null,phones:[{phone:'+79000000001'}],emails:[{email:'cached@example.test'}],
  social_networks:[],working_hours:[],map_embed:null,primary_phone:'+79000000001',primary_email:'cached@example.test'};

describe('public contact shared cache',()=>{
  it('does not present stale contacts or legacy fallbacks after reconciliation 503; successful retry restores new values',async()=>{
    const cache=new Map();
    const wrapper=({children}:{children:ReactNode})=><SWRConfig value={{provider:()=>cache,fallback:{'/contact':{contact:old}},revalidateOnMount:false}}>{children}</SWRConfig>;
    const hook=renderHook(()=>usePublicContact(),{wrapper});
    expect(resolvePublicContact(hook.result.current.contact).phone).toBe('+7 900 000 00 01');
    fakes.get.mockRejectedValueOnce(Object.assign(new Error('blocked'),{status:503,data:{code:'contact_settings_reconciliation_required'}}));
    await act(async()=>{ await hook.result.current.mutate().catch(()=>undefined); });
    await waitFor(()=>expect(hook.result.current.contact).toBeNull());
    expect(resolvePublicContact(hook.result.current.contact)).toEqual({phone:null,phoneHref:null,email:null,hours:[]});
    fakes.get.mockResolvedValueOnce({contact:{...old,primary_phone:'+79000000002',primary_email:'updated@example.test'}});
    await act(async()=>{ await hook.result.current.mutate(); });
    await waitFor(()=>expect(resolvePublicContact(hook.result.current.contact).email).toBe('updated@example.test'));
  });
});
