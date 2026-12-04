export default function Levels() {
  return (
    <section className="page">
      <h1>Levels</h1>
      <p className="lede">
        Sixteen channel levels, master, power, and fade — wired to PHP cmd queue in a later
        phase.
      </p>
      <div className="stub-panel">
        <p>Placeholder shell. Live controls will enqueue <code>set_levels</code> / <code>set_master</code> commands.</p>
        <div className="stub-meta">
          <span>16 channels · 0–4095</span>
          <span>master 0–100</span>
          <span>MQTT-style HTTPS</span>
        </div>
      </div>
    </section>
  )
}
