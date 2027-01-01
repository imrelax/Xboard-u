// Transform the actual viewport, never a clone of the page or its form fields.
function fly(main, from) {
  const workspace = main.parentElement
  const to = main.getBoundingClientRect()
  if (!to.width || !to.height || !main.animate) return

  const dx = from.left + from.width / 2 - to.left
  const dy = from.top + from.height / 2 - to.top
  function frame(progress, sx, sy) {
    const x = dx * (1 - progress) + to.width * (progress - sx) / 2
    const y = dy * (1 - progress) + to.height * (progress - sy) / 2
    return {
      transformOrigin: '0 0',
      transform: `translate3d(${x}px, ${y}px, 0) scale(${sx}, ${sy})`,
      pointerEvents: 'none',
      zIndex: 1,
    }
  }

  const base = getComputedStyle(main).backgroundColor
  const surface = getComputedStyle(main).getPropertyValue('--background')
  const shadow = '0 22px 60px rgba(2, 16, 34, .28)'
  const animation = main.animate([
    {
      ...frame(0, Math.min(.21, from.width / to.width), from.height / to.height),
      backgroundColor: surface, opacity: .76, borderRadius: '120px', boxShadow: shadow,
      easing: 'cubic-bezier(.32, .16, .68, .46)',
    },
    {
      ...frame(.21, .26, .26), offset: .19,
      backgroundColor: surface, opacity: 1, borderRadius: '44px', boxShadow: shadow,
      easing: 'cubic-bezier(.28, .38, .58, .8)',
    },
    {
      ...frame(.8, .76, .76), offset: .46,
      backgroundColor: surface, opacity: 1, borderRadius: '19px', boxShadow: shadow,
      easing: 'cubic-bezier(.15, .7, .2, 1)',
    },
    {
      ...frame(1, 1, 1),
      backgroundColor: base, opacity: 1, borderRadius: '0px', boxShadow: '0 0 0 transparent',
    },
  ], { id: 'aurora-flight', duration: to.width < 700 ? 390 : 480 })

  // Only the outer flex box clips the origin. Keep main's own scrollport intact.
  const overflow = workspace.style.overflow
  workspace.style.overflow = 'visible'
  let restored = false
  function restore() {
    if (restored) return
    restored = true
    workspace.style.overflow = overflow
  }
  animation.finished.then(restore, restore)
  return () => {
    animation.cancel()
    restore()
  }
}

function path(hash) {
  return hash.slice(1).split('?')[0] || '/'
}

export function startFlights() {
  let pending, cancelFlight

  function reset() {
    pending?.()
    cancelFlight?.()
    pending = cancelFlight = null
  }

  function click(event) {
    const link = event.target.closest?.('[data-xb="sidebar"] a[data-xb="menu-item"]')
    if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey ||
        event.ctrlKey || event.shiftKey || event.altKey) return
    reset()
    const start = path(location.hash)
    const target = path(link.hash)
    const main = document.querySelector('main[data-xb="content"]')
    if (!main || start === target || !link.hash) return

    // Measure in capture phase: selecting a route also unmounts the mobile drawer.
    const from = link.getBoundingClientRect()
    const previous = main.querySelector('h1, h2')
    const pluginSwitch = start.startsWith('/plugins/') && target.startsWith('/plugins/')

    // React Router can keep the previous page or show a lazy fallback while the
    // new module loads. Wait for its actual commit, not a fixed navigation delay.
    const observer = new MutationObserver(records => {
      const current = path(location.hash)
      if (current !== target) {
        if (current !== start) reset()
        return
      }
      const heading = main.querySelector('h1, h2')
      if (!heading?.getClientRects().length || main.closest('[inert]')) return
      // Two plugin pages may reuse a heading. Their contents still commit inside main,
      // even when the original link has left the mobile drawer.
      if (heading === previous && !(pluginSwitch && records.some(r => main.contains(r.target)))) return
      pending()
      pending = null
      cancelFlight = fly(main, from)
    })
    const timeout = setTimeout(reset, 3000)
    pending = () => {
      clearTimeout(timeout)
      observer.disconnect()
    }
    observer.observe(main.parentElement, {
      childList: true, subtree: true, attributeFilter: ['inert', 'aria-current'],
    })
  }

  document.addEventListener('click', click, true)
  window.addEventListener('resize', reset)
  window.addEventListener('popstate', reset)
  return () => {
    document.removeEventListener('click', click, true)
    window.removeEventListener('resize', reset)
    window.removeEventListener('popstate', reset)
    reset()
  }
}
