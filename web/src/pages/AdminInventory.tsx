import { useEffect, useMemo, useState } from 'react'
import {
  listInventory,
  productNameToken,
  reissueClaim,
  unregisterDevice,
  type DeviceTypeCatalogEntry,
  type InventoryDevice,
} from '../api/devices'
import { BRAND_ASSETS, productDisplayName } from '../brand/assets'
import DeviceTypeBadge from '../components/DeviceTypeBadge'
import {
  encodeFactorySetLine,
  pickFactorySerialPort,
  pickResponsiveFactoryPort,
  writeFactoryIdentity,
} from '../flash/factorySerial'
import {
  checkWebSerialSupport,
  listGrantedSerialPorts,
  requestSerialPort,
} from '../flash/webSerialSupport'

function fmtTs(ms: number | null | undefined): string {
  if (!ms) return '—'
  try {
    return new Date(ms).toLocaleString()
  } catch {
    return String(ms)
  }
}

function downloadDataUrl(dataUrl: string, filename: string): void {
  const a = document.createElement('a')
  a.href = dataUrl
  a.download = filename
  a.rel = 'noopener'
  document.body.appendChild(a)
  a.click()
  a.remove()
}

function QrDownloadIcon() {
  return (
    <svg
      width="16"
      height="16"
      viewBox="0 0 24 24"
      fill="none"
      aria-hidden="true"
      focusable="false"
    >
      <path
        d="M4 4h7v7H4V4zm2 2v3h3V6H6zm7-2h7v7h-7V4zm2 2v3h3V6h-3zM4 13h7v7H4v-7zm2 2v3h3v-3H6zm9 0h2v2h-2v-2zm4-2h3v3h-2v2h-2v-2h-3v-3h2v-2h2v2zm-4 6h2v3h-2v-3zm4 2h3v3h-3v-3z"
        fill="currentColor"
      />
    </svg>
  )
}

function typeLabel(d: InventoryDevice, catalog: DeviceTypeCatalogEntry[]): string {
  if (d.device_type_label?.trim()) return d.device_type_label.trim()
  const key = (d.device_type ?? '').toLowerCase()
  const hit = catalog.find((c) => c.device_type === key)
  if (hit) return hit.label
  return productDisplayName(d.device_type) || productNameToken(d.device_type) || d.device_type || '—'
}

export default function AdminInventory() {
  const [devices, setDevices] = useState<InventoryDevice[]>([])
  const [catalog, setCatalog] = useState<DeviceTypeCatalogEntry[]>([])
  const [typeFilter, setTypeFilter] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [status, setStatus] = useState<string | null>(null)
  const [loading, setLoading] = useState(true)
  const [qrBusyId, setQrBusyId] = useState<string | null>(null)
  const [unregisterBusyId, setUnregisterBusyId] = useState<string | null>(null)
  const [factorySetLine, setFactorySetLine] = useState<string | null>(null)
  const [pendingFactoryWrite, setPendingFactoryWrite] = useState<{
    serial: string
    deviceId: string
    qrPayload: string
    displayName?: string
  } | null>(null)
  const [nvsBusy, setNvsBusy] = useState(false)
  const webSerial = checkWebSerialSupport()

  useEffect(() => {
    let cancelled = false
    setLoading(true)
    void listInventory(typeFilter || null).then((res) => {
      if (cancelled) return
      setLoading(false)
      if (res.error) {
        setError(res.message ?? res.error)
        setDevices([])
        setCatalog(res.device_types ?? [])
        return
      }
      setError(null)
      setDevices(res.devices)
      setCatalog(res.device_types ?? [])
    })
    return () => {
      cancelled = true
    }
  }, [typeFilter])

  const filterOptions = useMemo(() => {
    const rows = [...catalog]
    const seen = new Set(rows.map((c) => c.device_type))
    for (const d of devices) {
      const t = (d.device_type ?? '').toLowerCase()
      if (t && !seen.has(t)) {
        seen.add(t)
        rows.push({
          device_type: t,
          label: typeLabel(d, rows),
          builtin: false,
          raw_state: t !== 'lynx_led',
        })
      }
    }
    return rows
  }, [catalog, devices])

  async function onDownloadClaimQr(device: InventoryDevice) {
    const ok = window.confirm(
      `Download a fresh claim QR for ${device.serial}?\n\n` +
        'This rotates the claim secret and immediately invalidates any claim QR already stored on the device TFT / factory NVS. ' +
        'After download, write the new payload to the device (Write factory NVS) or the on-screen QR will not scan.',
    )
    if (!ok) return

    setError(null)
    setStatus(null)
    setFactorySetLine(null)
    setPendingFactoryWrite(null)
    setQrBusyId(device.id)
    try {
      const res = await reissueClaim(device.id)
      if (res.error || !res.claim?.qr_payload) {
        setError(res.message ?? res.error ?? 'Could not re-issue claim QR')
        return
      }
      const qrPayload = res.claim.qr_payload
      const { toDataURL } = await import('qrcode')
      const dataUrl = await toDataURL(qrPayload, {
        errorCorrectionLevel: 'M',
        margin: 2,
        width: 512,
        color: { dark: '#000000', light: '#ffffff' },
      })
      const safeSerial = device.serial.replace(/[^A-Z0-9-]+/gi, '_')
      downloadDataUrl(dataUrl, `lynx-claim-${safeSerial}.png`)

      const identity = {
        serial: device.serial,
        deviceId: device.id,
        qrPayload,
        displayName: device.display_name ?? undefined,
      }
      setPendingFactoryWrite(identity)
      setFactorySetLine(encodeFactorySetLine(identity))
      setStatus(
        `Downloaded claim QR for ${device.serial}. Previous payloads (including the device TFT QR) are invalid — use Write factory NVS below so the panel matches this PNG.`,
      )
    } catch (err) {
      setError(err instanceof Error ? err.message : String(err))
    } finally {
      setQrBusyId(null)
    }
  }

  async function onWriteFactoryNvs() {
    if (!pendingFactoryWrite) return
    if (!webSerial.supported) {
      setError(webSerial.reason ?? 'Web Serial not available — paste FACTORY_SET on a serial monitor instead.')
      return
    }
    setNvsBusy(true)
    setError(null)
    try {
      const portPickOpts = { preferUartBridge: true }
      let ports = await listGrantedSerialPorts()
      let listed = await pickResponsiveFactoryPort(ports, undefined, portPickOpts)
      if (!listed) {
        const port = await requestSerialPort()
        ports = await listGrantedSerialPorts()
        listed =
          (await pickResponsiveFactoryPort(ports, undefined, portPickOpts)) ??
          ports.find((p) => p.port === port) ??
          pickFactorySerialPort(ports, undefined, portPickOpts)
      }
      if (!listed) {
        setError('No USB serial port selected.')
        return
      }
      setStatus(`Writing factory identity via ${listed.label}…`)
      const write = await writeFactoryIdentity(
        listed.port,
        {
          serial: pendingFactoryWrite.serial,
          deviceId: pendingFactoryWrite.deviceId,
          qrPayload: pendingFactoryWrite.qrPayload,
          displayName: pendingFactoryWrite.displayName,
        },
        { portLabel: listed.label },
      )
      if (write.ok) {
        setStatus(
          `Factory NVS updated for ${pendingFactoryWrite.serial} (FACTORY_OK). Device TFT claim QR should now match the downloaded PNG.`,
        )
      } else {
        setError(write.error ?? 'Factory NVS write failed')
        setStatus(
          'Paste the FACTORY_SET line below on the CP210x/USB port (firmware v0.1.18+), then reopen Claim QR on the device.',
        )
      }
    } catch (err) {
      setError(err instanceof Error ? err.message : String(err))
    } finally {
      setNvsBusy(false)
    }
  }

  async function onUnregister(device: InventoryDevice) {
    const ok = window.confirm(
      `Unregister ${device.serial}? This removes the Ace Host registration and frees the serial.`,
    )
    if (!ok) return
    setError(null)
    setStatus(null)
    setUnregisterBusyId(device.id)
    try {
      const res = await unregisterDevice(device.id)
      if (res.error || !res.ok) {
        setError(res.message ?? res.error ?? 'Unregister failed')
        return
      }
      setDevices((prev) => prev.filter((d) => d.id !== device.id))
      setStatus(`Unregistered ${device.serial}.`)
    } catch (err) {
      setError(err instanceof Error ? err.message : String(err))
    } finally {
      setUnregisterBusyId(null)
    }
  }

  return (
    <section className="page">
      <h1>Field inventory</h1>
      <p className="lede">
        Devices with product type, status, serial, connection, and owner. Filter by{' '}
        <code>device_type</code> for Lynx PoolMan, Lynx Green Thumb, Lynx LED DRIVER, or any
        catalog product. Pre-provisioned rows can download a fresh opaque claim QR — that{' '}
        <strong>rotates</strong> the claim secret and invalidates the QR already in device factory
        NVS / on the TFT. After download, write the new payload to the device. Unregister removes
        the backend registration.
      </p>

      <div className="inventory-filters">
        <label className="inventory-filter">
          <span>Product type</span>
          <select
            value={typeFilter}
            onChange={(e) => setTypeFilter(e.target.value)}
            aria-label="Filter inventory by device type"
          >
            <option value="">All types</option>
            {filterOptions.map((c) => (
              <option key={c.device_type} value={c.device_type}>
                {c.label} ({c.device_type})
              </option>
            ))}
          </select>
        </label>
      </div>

      {loading ? <p className="muted-note">Loading…</p> : null}
      {error ? <p className="form-error">{error}</p> : null}
      {status ? <p className="status-line">{status}</p> : null}
      {pendingFactoryWrite ? (
        <div className="control-actions" style={{ marginBottom: '1rem' }}>
          <button
            type="button"
            className="btn-primary"
            disabled={nvsBusy || !webSerial.supported}
            onClick={() => void onWriteFactoryNvs()}
          >
            {nvsBusy ? 'Writing NVS…' : 'Write factory NVS'}
          </button>
          <span className="muted-note">
            Syncs the downloaded claim QR onto PoolMan (USB, firmware v0.1.18+).
          </span>
        </div>
      ) : null}
      {factorySetLine ? (
        <p className="ota-url">
          Manual FACTORY_SET:{' '}
          <code>{factorySetLine}</code>
        </p>
      ) : null}

      {!loading && !error && devices.length === 0 ? (
        <div className="brand-empty-state">
          <img
            className="brand-empty-art"
            src={BRAND_ASSETS.supportEmpty}
            alt=""
            decoding="async"
          />
          <p className="muted-note">
            {typeFilter
              ? `No devices registered for ${typeFilter}.`
              : 'No devices registered yet. Flash or register PoolMan, Green Thumb, or LED DRIVER hardware to populate inventory.'}
          </p>
        </div>
      ) : null}

      {devices.length > 0 ? (
        <div className="inventory-wrap">
          <table className="inventory-table">
            <thead>
              <tr>
                <th>Serial</th>
                <th>Type</th>
                <th>Name</th>
                <th>Status</th>
                <th>Connection</th>
                <th>Owner</th>
                <th>Firmware</th>
                <th>Last seen</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              {devices.map((d) => (
                <tr key={d.id}>
                  <td>
                    <code>{d.serial}</code>
                  </td>
                  <td>
                    <DeviceTypeBadge
                      deviceType={d.device_type}
                      label={typeLabel(d, catalog)}
                      className="device-type-badge inventory-type"
                    />
                  </td>
                  <td>{d.display_name ?? '—'}</td>
                  <td>
                    <span className="inventory-status">
                      {d.status}
                      {d.status === 'pre_provisioned' ? (
                        <button
                          type="button"
                          className="inventory-qr-btn"
                          title="Download provisioning claim QR"
                          aria-label={`Download claim QR for ${d.serial}`}
                          disabled={qrBusyId === d.id}
                          onClick={() => void onDownloadClaimQr(d)}
                        >
                          <QrDownloadIcon />
                        </button>
                      ) : null}
                    </span>
                  </td>
                  <td>{d.connection_status_label ?? d.connection_status ?? '—'}</td>
                  <td>{d.owner_email ?? '—'}</td>
                  <td>{d.firmware_version ?? '—'}</td>
                  <td>{fmtTs(d.last_seen_at)}</td>
                  <td>
                    <button
                      type="button"
                      className="btn-secondary"
                      disabled={unregisterBusyId === d.id}
                      onClick={() => void onUnregister(d)}
                    >
                      Unregister
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      ) : null}
    </section>
  )
}
