import { HOMEOWNER_WEB_CONTROL } from '../config/features'
import HomeownerControlMoved from '../pages/HomeownerControlMoved'

type Props = {
  children: React.ReactNode
  surface: string
}

/** Renders children only when HOMEOWNER_WEB_CONTROL is enabled; otherwise the moved notice. */
export default function HomeownerControlGate({ children, surface }: Props) {
  if (!HOMEOWNER_WEB_CONTROL) {
    return <HomeownerControlMoved surface={surface} />
  }
  return <>{children}</>
}
