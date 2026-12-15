import { deviceFamilyVisual } from '../brand/assets'

type Props = {
  deviceType?: string | null
  /** Optional catalog label override from Ace Host. */
  label?: string | null
  className?: string
}

/** Compact type chip with product tile for inventory / flash / OTA rows. */
export default function DeviceTypeBadge({
  deviceType,
  label,
  className = 'device-type-badge',
}: Props) {
  const visual = deviceFamilyVisual(deviceType)
  const text = label?.trim() || visual.productName

  return (
    <span className={className} title={deviceType ?? undefined}>
      <img
        className="device-type-badge-tile"
        src={visual.tile}
        alt=""
        decoding="async"
        draggable={false}
      />
      <span className="device-type-badge-label">{text}</span>
    </span>
  )
}
