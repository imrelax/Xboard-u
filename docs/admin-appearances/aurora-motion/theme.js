import { startRain } from './lib/rain.js'
import { startFlights } from './lib/flight.js'

let stop

function sync() {
  const layer = document.querySelector('[data-xb-theme-layer]')
  if (!layer || document.documentElement.dataset.xbThemeMotion !== 'on') {
    stop?.()
    stop = null
  } else if (!stop) {
    const stopFlights = startFlights()
    const stopRain = startRain(layer)
    stop = () => {
      stopFlights()
      stopRain()
    }
  }
}

window.addEventListener('xb:theme-motion-change', sync)
sync()
