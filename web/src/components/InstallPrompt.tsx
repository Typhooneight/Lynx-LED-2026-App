import { useEffect, useState } from 'react'

const STORAGE_KEY = 'lynx_led_a2hs_dismissed'

type PlatformHint = 'ios' | 'android' | 'desktop' | 'standalone'

type BeforeInstallPromptEvent = Event & {
  prompt: () => Promise<void>
  userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }>
}

function detectPlatform(): PlatformHint {
  if (typeof window === 'undefined') return 'desktop'
  const standalone =
    window.matchMedia('(display-mode: standalone)').matches ||
    ('standalone' in navigator &&
      (navigator as Navigator & { standalone?: boolean }).standalone === true)
  if (standalone) return 'standalone'

  const ua = navigator.userAgent || ''
  const isIos =
    /iPad|iPhone|iPod/.test(ua) ||
    (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)
  if (isIos) return 'ios'

  if (/Android/i.test(ua)) return 'android'
  return 'desktop'
}

export default function InstallPrompt() {
  const [platform, setPlatform] = useState<PlatformHint>('desktop')
  const [visible, setVisible] = useState(false)
  const [deferred, setDeferred] = useState<BeforeInstallPromptEvent | null>(null)

  useEffect(() => {
    const hint = detectPlatform()
    setPlatform(hint)
    if (hint === 'standalone') return
    try {
      if (localStorage.getItem(STORAGE_KEY) === '1') return
    } catch {
      /* private mode — still show once per session */
    }
    setVisible(true)

    const onBeforeInstall = (event: Event) => {
      event.preventDefault()
      setDeferred(event as BeforeInstallPromptEvent)
    }
    window.addEventListener('beforeinstallprompt', onBeforeInstall)
    return () => window.removeEventListener('beforeinstallprompt', onBeforeInstall)
  }, [])

  function dismiss() {
    try {
      localStorage.setItem(STORAGE_KEY, '1')
    } catch {
      /* ignore */
    }
    setVisible(false)
  }

  async function installChrome() {
    if (!deferred) return
    await deferred.prompt()
    try {
      await deferred.userChoice
    } catch {
      /* ignore */
    }
    setDeferred(null)
    dismiss()
  }

  if (!visible || platform === 'standalone') return null

  return (
    <aside className="install-prompt" role="region" aria-label="Install Lynx Devices Admin">
      <div className="install-prompt-body">
        <strong className="install-prompt-title">Add Lynx Devices Admin to your home screen</strong>
        {platform === 'ios' && (
          <p className="install-prompt-copy">
            In Safari, tap Share, then <em>Add to Home Screen</em>.
          </p>
        )}
        {platform === 'android' && (
          <p className="install-prompt-copy">
            {deferred
              ? 'Install for a full-screen shortcut without the browser chrome.'
              : 'In Chrome, open the menu and choose Install app or Add to Home screen.'}
          </p>
        )}
        {platform === 'desktop' && (
          <p className="install-prompt-copy">
            {deferred
              ? 'Install Lynx Devices Admin as an app for quicker access.'
              : 'On a phone, open this site in Safari or Chrome to add it to your home screen.'}
          </p>
        )}
      </div>
      <div className="install-prompt-actions">
        {(platform === 'android' || platform === 'desktop') && deferred && (
          <button type="button" className="btn-primary install-prompt-install" onClick={() => void installChrome()}>
            Install
          </button>
        )}
        <button type="button" className="btn-secondary install-prompt-dismiss" onClick={dismiss}>
          Not now
        </button>
      </div>
    </aside>
  )
}
