import { startRain } from './lib/rain.js'
import { startFlights } from './lib/flight.js'

let rain, stopFlights

function factor(value, minimum) {
  const number = Number(value)
  return number >= minimum && number <= 2 ? number : 1
}

// Site settings never override the viewer's motion or accessibility preferences.
function sync() {
  const layer = document.querySelector('[data-xb-theme-layer]')
  const playing = layer && document.documentElement.dataset.xbThemeMotion === 'on'
  const config = window.settings?.appearance?.script ?? {}

  if (playing && config.flight_enabled !== false) {
    stopFlights ??= startFlights()
  } else {
    stopFlights?.()
    stopFlights = null
  }

  const enabled = playing && config.rain_enabled !== false
  const size = factor(config.rain_size, .5)
  const density = factor(config.rain_density, .25)
  const speed = factor(config.rain_speed, .25)
  if (rain && (!enabled || rain.layer !== layer || rain.size !== size ||
      rain.density !== density || rain.speed !== speed)) {
    rain.stop()
    rain = null
  }
  if (enabled && !rain) {
    rain = { layer, size, density, speed, stop: startRain(layer, { size, density, speed }) }
  }
}

window.addEventListener('xb:theme-motion-change', sync)
window.addEventListener('xb:admin-appearance-applied', sync)
sync()
