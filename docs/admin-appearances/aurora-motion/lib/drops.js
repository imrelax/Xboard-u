// Bake miniature water lenses once. The animation then only blits their shapes.
// Each lens sees a different part of the inverted landscape and a narrow sky reflection.
const size = 64
export const variants = 12
const skies = new Map()

export function sky(dark) {
  if (!skies.has(dark)) {
    const image = new Image()
    image.src = new URL(dark ? '../assets/night.webp' : '../assets/day.webp', import.meta.url)
    skies.set(dark, image.decode().then(() => {
      const buffer = document.createElement('canvas')
      buffer.width = 160
      buffer.height = 90
      const ctx = buffer.getContext('2d')
      ctx.drawImage(image, 0, 0, 160, 90)
      return ctx.getImageData(0, 0, 160, 90).data
    }).catch(() => null))
  }
  return skies.get(dark)
}

const clamp = n => Math.max(0, Math.min(1, n))
const sq = x => x * x

export function lenses(dark, landscape) {
  const sheet = document.createElement('canvas')
  sheet.width = variants * size
  sheet.height = size
  const ctx = sheet.getContext('2d')
  if (!ctx) return null
  const pixels = ctx.createImageData(sheet.width, size)
  const data = pixels.data
  const light = dark ? [173, 224, 251] : [249, 253, 255]
  const tint = dark ? [13, 44, 69] : [120, 160, 183]

  for (let i = 0; i < variants; i++) {
    const lean = Math.sin(i * 7.5)
    const bend = Math.cos(i * 3.8)
    for (let row = 0; row < size; row++) {
      const y = (row + .5 - size / 2) / 24
      for (let col = 0; col < size; col++) {
        // A pinned contact line is uneven. Gravity pools water at its lower edge.
        const x = (col + .5 - size / 2) / 24 - lean * .12 * y - bend * .07 * y * y
        const r2 = sq(x / (1 + .12 * y + bend * .07 * Math.cos(6 * y))) + sq(y + lean * .055 * Math.sin(5 * x))
        const k = 4 * (row * sheet.width + i * size + col)
        if (r2 > 1) {
          // Soft contact shadow outside the meniscus.
          data[k + 3] = Math.max(0, 1 - (r2 - 1) * 2.4) * (52 + 29 * y)
          continue
        }
        const z = Math.sqrt(1 - r2)
        const u = clamp(.5 + .14 * lean - .46 * x / (.46 + z))
        const v = clamp(.5 + .07 * bend - .57 * y / (.42 + z))
        const sample = (Math.floor(u * 159) + 160 * Math.floor(v * 89)) * 4
        const skyEdge = y - .23 * lean * x - .09 * bend
        const shade = (.18 + .85 * z) * (.36 + .64 * clamp(5 * skyEdge + .2))
        const caustic = Math.exp(-sq((skyEdge - .62 + .32 * sq(x)) * 5.3) - sq((x - .25 * bend) * 1.8))
        const glint = Math.exp(-sq((x + .37 + .12 * lean) * 8) - sq((y + .61 - .25 * x) * 14))
        const rim = Math.exp(-sq((r2 - .88) * 10)) * clamp(.25 - x * .35 - y * .6)
        const spec = (dark ? 1.12 + .21 * lean : .91) * caustic + .51 * rim + 1.46 * glint
        for (let c = 0; c < 3; c++) {
          const reflected = landscape ? landscape[sample + c] : tint[c]
          data[k + c] = (.86 * reflected + .14 * tint[c]) * shade + light[c] * spec
        }
        data[k + 3] = 255 * clamp(.54 + .33 * r2 + spec)
      }
    }
  }
  ctx.putImageData(pixels, 0, 0)
  return sheet
}
