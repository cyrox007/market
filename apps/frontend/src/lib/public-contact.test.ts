import { describe,expect,it } from 'vitest';
import type { ContactInfo } from './api';
import { displayPublicPhone,resolvePublicContact,resolvePurposeContact,publicSocialLinks } from './public-contact';

const empty: ContactInfo={company_name:null,address:null,phones:[],emails:[],social_networks:[],working_hours:[],map_embed:null};
describe('public contact resolution',()=>{
  it('uses server selected primary and normalized callable number',()=>{
    const result=resolvePublicContact({...empty,phones:[{phone:'+7 (900) 000-00-01'},{phone:'8 (900) 000-00-02',is_primary:true}],primary_phone:'8 (900) 000-00-02',primary_email:'test@example.test',working_hours:[{day:'Пн–Пт',hours:'9–18'}]});
    expect(result).toEqual({phone:'8 900 000 00 02',phoneHref:'tel:+79000000002',email:'test@example.test',hours:['Пн–Пт 9–18']});
  });
  it.each([
    ['8 (800) 222-85-86','8 800 222 85 86'],
    ['78002228586','7 800 222 85 86'],
    ['+78002228586','+7 800 222 85 86'],
    ['8002228586','+7 800 222 85 86'],
  ])('formats %s without changing callable number', (value, expected) => {
    expect(displayPublicPhone(value)).toBe(expected);
    expect(resolvePublicContact({...empty,primary_phone:value})).toMatchObject({phone:expected,phoneHref:'tel:+78002228586'});
  });
  it('explicit empty does not resurrect old fallbacks; legacy NULL only keeps existing static display',()=>{
    expect(resolvePublicContact({...empty,primary_phone:null,primary_email:null,phones_configured:true,emails_configured:true,working_hours_configured:true})).toEqual({phone:null,phoneHref:null,email:null,hours:[]});
    const fallback=resolvePublicContact({...empty,primary_phone:null,primary_email:null,phones_configured:false,emails_configured:false,working_hours_configured:false});
    expect(fallback.phoneHref).toMatch(/^tel:\+7\d{10}$/); expect(fallback.email).not.toBeNull(); expect(fallback.hours).toEqual(['Пн–Пт 9:00–18:00']);
    expect(resolvePublicContact(null).phone).toBeNull();
  });
  it('legacy arrays tolerate scalar and malformed records',()=>{
    const legacy={...empty,phones:['not a phone','+79000000002'],emails:['invalid','legacy@example.test']} as unknown as ContactInfo;
    expect(resolvePublicContact(legacy).phoneHref).toBe('tel:+79000000002');
    expect(resolvePublicContact(legacy).email).toBe('legacy@example.test');
  });
  it('department requires explicit purpose, not the general mailbox',()=>{
    expect(resolvePurposeContact({...empty,emails:[{email:'general@example.test'}]},'claims').email).toBeNull();
    expect(resolvePurposeContact({...empty,emails:[{email:'general@example.test'},{email:'claims@example.test',purpose:'claims'}]},'claims').email).toBe('claims@example.test');
  });
  it('rejects generic social homepage and untrusted host or scheme',()=>{
    expect(publicSocialLinks({...empty,social_networks:[{url:'https://vk.com'},{url:'javascript:alert(1)'},{url:'https://vk.com.evil.test/a'},{url:'https://wa.me/79000000002'}]})).toEqual([{kind:'whatsapp',url:'https://wa.me/79000000002'}]);
  });
});
