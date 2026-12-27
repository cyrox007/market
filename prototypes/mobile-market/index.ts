import { registerRootComponent } from 'expo';
import App from './App';
import PilotApp from './src/pilot/PilotApp';
import {PILOT_ENABLED} from './src/pilot/client';
registerRootComponent(PILOT_ENABLED ? PilotApp : App);
