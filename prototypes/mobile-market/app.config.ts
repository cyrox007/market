import type {ConfigContext,ExpoConfig} from 'expo/config';
// The historic prototype stays byte-for-byte unchanged unless this explicit test build is selected.
export default ({config}:ConfigContext):ExpoConfig=>{
 const pilot=process.env.MARKET_ANDROID_PILOT_BUILD==='1';
 const publicPilot=process.env.EXPO_PUBLIC_MARKET_ANDROID_PILOT_BUILD==='1';
 if(pilot!==publicPilot)throw new Error('Pilot build flags must match');
 if(!pilot)return config;
 if(process.env.EXPO_PUBLIC_MARKET_ANDROID_PILOT_ORIGIN!=='https://localhost:8765')throw new Error('Only sealed pilot HTTPS loopback is supported');
 return {...config,name:'Светофор мебели — тестовый стенд',slug:'market-android-pilot',scheme:'market-pilot',android:{...config.android,package:'test.market.androidpilot',allowBackup:false,blockedPermissions:['android.permission.POST_NOTIFICATIONS','android.permission.SYSTEM_ALERT_WINDOW','android.permission.READ_EXTERNAL_STORAGE','android.permission.WRITE_EXTERNAL_STORAGE','android.permission.VIBRATE']},updates:{...config.updates,enabled:false}};
};
