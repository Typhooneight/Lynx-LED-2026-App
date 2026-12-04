type Props = {
  title: string
  note: string
}

export default function Placeholder({ title, note }: Props) {
  return (
    <section className="page">
      <h1>{title}</h1>
      <p className="lede">{note}</p>
    </section>
  )
}
