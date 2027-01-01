import { lenses, sky, variants } from './drops.js'

const random = (min, max) => min + Math.random() * (max - min)
const frame = 1000 / 30

function pane(width, height, options) {
  const area = Math.min(2.2, width * height / 1e6)
  const density = Math.max(.3, area) * options.density
  const scale = (width < 650 ? .86 : 1) * options.size
  const count = Math.round(350 * density)
  const beads = []
  const streams = []

  function drop(x, y, r, life) {
    return {
      x, y, r, life, age: 0, kind: Math.floor(random(0, variants)),
      aspect: random(.67, 1.1), shine: random(.75, 1),
    }
  }

  function sprinkle(initial = false) {
    const r = (.85 + Math.random() ** 2.45 * 5.9) * scale
    const bead = drop(random(0, width), random(0, height), r, random(9, 27))
    if (initial) bead.age = random(.5, bead.life)
    beads.push(bead)
    if (!initial && r > 4 * scale) {
      // A larger impact scatters a few pinpricks outside its contact edge.
      for (let i = 0; i < 3; i++) {
        const angle = random(0, 2 * Math.PI)
        const distance = r * random(1.3, 2.6)
        beads.push(drop(bead.x + Math.cos(angle) * distance, bead.y + Math.sin(angle) * distance,
          random(.65, 1.5) * scale, random(2, 7)))
      }
    }
  }

  function stream(initial = false) {
    const r = random(6.6, 11.3) * scale
    const x = random(0, width)
    const y = initial ? random(0, height) : random(-15, height * .64)
    return Object.assign(drop(x, y, r, Infinity), {
      track: [], age: initial ? 1 : 0, phase: random(0, 6.28), v: 0,
      stuck: random(.12, 1.1), run: random(45, 210), next: 0,
    })
  }

  // Wet tracks break into smaller beads as the moving drop loses water.
  function advance(d, dt) {
    d.stuck -= dt
    // Keep the original flow independent of the chosen visual radius.
    const speed = d.stuck > 0 ? 0 : Math.max(48, 34 * (d.r / options.size - 3.4))
    d.v += (speed - d.v) * (1 - Math.exp(-dt * 11))
    const dy = d.v * dt
    if (dy < .01) return
    d.y += dy
    d.x += dy * (.15 * Math.sin(d.y / 39 + d.phase) + .06 * Math.cos(d.y / 9 + d.phase))
    d.run -= dy
    if (d.run < 0) {
      d.run = random(35, 180)
      d.stuck = random(.14, 1.25)
    }

    // Only the few moving drops collect neighbours. Combine their volumes.
    for (const bead of beads) {
      if (!bead.life || Math.abs(bead.y - d.y) > d.r + bead.r) continue
      if ((bead.x - d.x) ** 2 + (bead.y - d.y) ** 2 > (d.r + bead.r) ** 2) continue
      d.x += (bead.x - d.x) * .22 * bead.r / d.r
      d.r = Math.min(12 * scale, Math.cbrt(d.r ** 3 + bead.r ** 3))
      bead.life = 0
    }

    d.next -= dy
    if (d.next <= 0 && beads.length < count * 2.5) {
      const r = d.r * random(.13, .48)
      const tail = drop(d.x + random(-2, 2), d.y - 1.52 * d.r, r, random(2, 7))
      tail.age = .4
      beads.push(tail)
      d.track.push(tail)
      if (d.track.length > 16) d.track.shift()
      d.next = random(2, 11) + r
      d.r *= .992
    }
  }

  for (let i = 0; i < count; i++) sprinkle(true)
  for (let i = 0; i < Math.ceil(density * 11); i++) streams.push(stream(true))
  // Start mid-shower, with some established trails even on the first frame.
  for (let i = 0; i < 30; i++) {
    for (const d of streams) advance(d, .033)
  }

  let rain = 0
  return (ctx, sheet, dt) => {
    ctx.clearRect(0, 0, width, height)
    const size = sheet.height
    function draw(d, stretch) {
      d.age += dt
      const impact = Math.max(0, 1 - d.age * 4)
      const squash = Math.sin(d.age * 36) * impact * .25
      const rx = d.r * (1 + squash) / Math.sqrt(stretch)
      const ry = d.r * (d.aspect - squash) * stretch
      ctx.globalAlpha = d.shine * Math.min(1, d.age * 15, Math.max(0, d.life - d.age))
      ctx.drawImage(sheet, d.kind * size, 0, size, size,
        d.x - rx * 4 / 3, d.y - ry * 4 / 3, rx * 8 / 3, ry * 8 / 3)
    }

    for (let i = 0; i < streams.length; i++) {
      const d = streams[i]
      advance(d, dt * options.speed)
      if (d.y > height + 20 || d.r < 3.3 * scale) streams[i] = stream()
    }
    // Damp trails dissipate faster than the beads they leave behind.
    ctx.lineCap = 'round'
    for (const d of streams) {
      let previous = d
      for (let i = d.track.length - 1; i >= 0; i--) {
        const point = d.track[i]
        if (point.age > 2 || !point.life) break
        ctx.beginPath()
        ctx.moveTo(previous.x, previous.y)
        ctx.lineTo(point.x, point.y)
        ctx.globalAlpha = .08 * (2 - point.age)
        ctx.lineWidth = d.r * .83
        ctx.strokeStyle = '#07192b'
        ctx.stroke()
        ctx.lineWidth = d.r * .45
        ctx.strokeStyle = '#85c6df'
        ctx.stroke()
        previous = point
      }
    }
    for (let i = beads.length - 1; i >= 0; i--) {
      const d = beads[i]
      if (d.age >= d.life) beads.splice(i, 1)
      else draw(d, 1)
    }
    for (const d of streams) draw(d, 1 + Math.min(.57, d.v / 400))
    rain += dt * count / 15
    while (rain >= 1) {
      if (beads.length < count * 2.5) sprinkle()
      rain--
    }
  }
}

export function startRain(layer, options) {
  const canvas = document.createElement('canvas')
  const ctx = canvas.getContext('2d')
  if (!ctx) return () => {}
  canvas.style.cssText = 'display:block;width:100%;height:100%'
  layer.append(canvas)
  let sheet, paint, request, previous = 0, next = 0
  let dark
  function light() {
    const night = document.documentElement.classList.contains('dark')
    if (night === dark) return
    dark = night
    sky(night).then(image => {
      if (canvas.isConnected && night === dark) sheet = lenses(night, image)
    })
  }

  function fit() {
    const { clientWidth: w, clientHeight: h } = layer
    if (!w || !h) return
    // Limit backing pixels on high-density displays without changing the drop sizes.
    const ratio = Math.min(devicePixelRatio, 2, Math.sqrt(3200000 / (w * h)))
    canvas.width = Math.round(w * ratio)
    canvas.height = Math.round(h * ratio)
    ctx.scale(canvas.width / w, canvas.height / h)
    paint = pane(w, h, options)
  }

  function tick(now) {
    if (!canvas.isConnected) return
    if (sheet && paint && now >= next - 1) {
      const elapsed = now - previous
      previous = now
      next = Math.max(now, next) + frame - Math.min(frame / 2, Math.max(0, now - next))
      paint(ctx, sheet, Math.min(elapsed, 66) / 1000)
    }
    request = requestAnimationFrame(tick)
  }

  const size = new ResizeObserver(fit)
  size.observe(layer)
  const mode = new MutationObserver(light)
  mode.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] })
  light()
  request = requestAnimationFrame(tick)
  return () => {
    cancelAnimationFrame(request)
    mode.disconnect()
    size.disconnect()
    canvas.remove()
  }
}
