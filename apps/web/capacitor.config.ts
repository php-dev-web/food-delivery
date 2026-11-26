import type { CapacitorConfig } from '@capacitor/cli'

const appId = process.env.CAPACITOR_APP_ID?.trim()
const appName = process.env.CAPACITOR_APP_NAME?.trim()

if (!appId || !appName) {
  throw new Error('Set CAPACITOR_APP_ID and CAPACITOR_APP_NAME from the company database before invoking Capacitor.')
}
if (!/^[A-Za-z][A-Za-z0-9_]*(\.[A-Za-z][A-Za-z0-9_]*)+$/.test(appId)) {
  throw new Error('CAPACITOR_APP_ID must be a valid reverse-DNS application identifier.')
}

const config: CapacitorConfig = {
  appId,
  appName,
  webDir: '.output/public',
  server: {
    androidScheme: 'https'
  },
  android: {
    buildOptions: {
      keystorePath: process.env.MOBILE_ANDROID_KEYSTORE_PATH,
      keystorePassword: process.env.MOBILE_ANDROID_KEYSTORE_PASSWORD,
      keystoreAlias: process.env.MOBILE_ANDROID_KEY_ALIAS,
      keystoreAliasPassword: process.env.MOBILE_ANDROID_KEY_PASSWORD,
      releaseType: 'AAB',
      signingType: 'jarsigner'
    }
  }
}

export default config

