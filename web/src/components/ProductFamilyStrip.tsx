import { PRODUCT_FAMILIES } from '../brand/assets'

type Props = {
  className?: string
  /** Show scene plates under each family (admin home / hub). */
  showScenes?: boolean
}

/**
 * Multi-product Lynx Devices strip: LED DRIVER, PoolMan (Control), Green Thumb (Automation).
 */
export default function ProductFamilyStrip({
  className = 'product-family-strip',
  showScenes = false,
}: Props) {
  return (
    <ul className={className} aria-label="Lynx Devices product family">
      {PRODUCT_FAMILIES.map((family) => (
        <li key={family.key} className="product-family-card">
          {showScenes ? (
            <img
              className="product-family-scene"
              src={family.scene}
              alt=""
              decoding="async"
              draggable={false}
            />
          ) : null}
          <div className="product-family-body">
            <img
              className="product-family-tile"
              src={family.tileIllustrated}
              alt=""
              decoding="async"
              draggable={false}
            />
            <div className="product-family-copy">
              <img
                className="product-family-lockup"
                src={family.lockup}
                alt={family.familyMark}
                decoding="async"
                draggable={false}
              />
              <strong>{family.productName}</strong>
              <span className="product-family-mark">Mark: Lynx {family.familyMark}</span>
            </div>
          </div>
        </li>
      ))}
    </ul>
  )
}
