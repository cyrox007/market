import { useEffect, useSyncExternalStore } from 'react';
import { Linking, Platform, Pressable, ScrollView, StatusBar, StyleSheet, Text, View } from 'react-native';
import { FixtureApi, ProofController } from './src/prototype';

const controller = new ProofController(new FixtureApi());
const C = { green: '#0A6044', yellow: '#FFD000', ink: '#141414', muted: '#6B6B6B', grey: '#F5F3F1', border: '#E8E5E1', white: '#FFFFFF' };
function Button({label,onPress,secondary=false,disabled=false}:{label:string;onPress:()=>void;secondary?:boolean;disabled?:boolean}){
  return <Pressable accessibilityRole="button" accessibilityLabel={label} accessibilityState={{disabled}} disabled={disabled} onPress={onPress} style={[styles.button,secondary&&styles.secondary,disabled&&styles.disabled]}><Text style={styles.buttonText}>{label}</Text></Pressable>;
}
export default function App(){
  const state=useSyncExternalStore(controller.subscribe,controller.getSnapshot,controller.getSnapshot);
  useEffect(()=>{
    let active=true;
    void Linking.getInitialURL().then(url=>{if(active&&url)void controller.openLink(url);}).catch(()=>{});
    const listener=Linking.addEventListener('url',event=>{void controller.openLink(event.url);});
    return ()=>{active=false;listener.remove();};
  },[]);
  const ownId=state.user?.id===1?101:202;
  return <View style={styles.root}>
    <StatusBar barStyle="dark-content" />
    <ScrollView contentContainerStyle={styles.container} keyboardShouldPersistTaps="handled">
      <Text style={styles.brand}>Светофор мебели</Text>
      <Text style={styles.title}>Мобильный прототип</Text>
      <Text style={styles.notice}>Только синтетические данные. Нет подключения к магазину, реальным аккаунтам, заказам или push.</Text>
      <View style={styles.card}>
        {state.phase!=='signed-in'?<>
          <Text style={styles.heading}>Тестовый вход</Text>
          <Text style={styles.description}>Два вымышленных аккаунта для проверки доступа и смены сессии. Реальные пароли не вводятся.</Text>
          <Button label="Войти как покупатель A" disabled={state.phase==='signing-in'} onPress={()=>void controller.login('first')}/>
          <Button label="Войти как покупатель B" secondary disabled={state.phase==='signing-in'} onPress={()=>void controller.login('second')}/>
          <Button label="Проверить ссылку до входа" secondary onPress={()=>void controller.openLink('market-prototype://orders/101')}/>
        </>:<>
          <Text style={styles.heading}>{state.user?.name}</Text>
          <View style={styles.row}><Button label="Профиль" secondary onPress={()=>void controller.navigate({type:'account'})}/><Button label="Уведомления" secondary onPress={()=>void controller.navigate({type:'notifications'})}/></View>
          <Button label="Мой тестовый заказ" onPress={()=>void controller.openLink(`market-prototype://orders/${ownId}`)}/>
          <Button label="Проверить недоступный заказ" secondary onPress={()=>void controller.openLink(`market-prototype://orders/${ownId===101?202:101}`)}/>
          {state.screen==='order'&&state.order&&<View style={styles.result}><Text style={styles.heading}>{state.order.number}</Text><Text style={styles.description}>{state.order.status}</Text></View>}
          {state.screen==='notifications'&&state.unreadCount!==null&&<View style={styles.result}><Text style={styles.heading}>Непрочитанные: {state.unreadCount}</Text><Text style={styles.description}>Синтетическая сводка, не push-доставка.</Text></View>}
          <Text style={styles.heading}>Тестовая подписка</Text>
          <Text style={styles.description}>Только локальная привязка в модели. Реальные разрешения ОС и регистрация устройства отключены.</Text>
          <Button label={state.push==='on'?'Отключить тестовую подписку':state.push==='pending'?'Отключить ожидающую подписку':'Включить тестовую подписку'} secondary onPress={()=>void controller.setFakePushConsent(state.push==='off')}/>
          <Button label="Выйти" secondary onPress={()=>void controller.logout()}/>
        </>}
        {!!state.message&&<Text accessibilityLiveRegion="polite" style={styles.message}>{state.message}</Text>}
      </View>
    </ScrollView>
  </View>;
}
const styles=StyleSheet.create({
  root:{flex:1,backgroundColor:C.grey,paddingTop:Platform.OS==='android'?(StatusBar.currentHeight??0):48},
  container:{padding:20,paddingBottom:40,gap:12,maxWidth:560,width:'100%',alignSelf:'center'},
  brand:{fontSize:18,fontWeight:'700',color:C.green},title:{fontSize:30,fontWeight:'700',color:C.ink},notice:{fontSize:14,lineHeight:21,color:C.muted},
  card:{padding:20,gap:12,borderWidth:1,borderColor:C.border,borderRadius:18,backgroundColor:C.white},heading:{fontSize:20,fontWeight:'700',color:C.ink},description:{fontSize:14,lineHeight:21,color:C.muted},
  button:{minHeight:48,paddingHorizontal:18,paddingVertical:12,borderRadius:26,alignItems:'center',justifyContent:'center',backgroundColor:C.yellow},secondary:{backgroundColor:C.grey,borderWidth:1,borderColor:C.border},disabled:{opacity:.5},buttonText:{fontSize:15,fontWeight:'600',color:C.ink,textAlign:'center'},
  row:{flexDirection:'row',flexWrap:'wrap',gap:8},result:{padding:14,backgroundColor:C.grey,borderRadius:12,gap:6},message:{fontSize:14,lineHeight:21,color:C.green,fontWeight:'500'},
});
