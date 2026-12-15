import { BRAND_ASSETS } from '../brand/assets'

type Props = {
  className?: string
  /** Accessible label; defaults to product name. */
  alt?: string
  /** Which lockup to show — portal chrome uses Devices umbrella. */
  product?: 'devices' | 'control' | 'automation' | 'led'
}

const SRC: Record<NonNullable<Props['product']>, string> = {
  devices: BRAND_ASSETS.logoDevices,
  control: BRAND_ASSETS.logoControl,
  automation: BRAND_ASSETS.logoAutomation,
  led: BRAND_ASSETS.logoLedDriver,
}

const ALT: Record<NonNullable<Props['product']>, string> = {
  devices: 'Lynx Devices',
  control: 'Lynx Control',
  automation: 'Lynx Automation',
  led: 'Lynx LED DRIVER',
}

export default function BrandLogo({
  className = 'brand-logo',
  alt,
  product = 'devices',
}: Props) {
  return (
    <img
      className={className}
      src={SRC[product]}
      alt={alt ?? ALT[product]}
      decoding="async"
      draggable={false}
    />
  )
}
