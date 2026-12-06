import http from 'k6/http'
import { check } from 'k6'

export const options = {
  discardResponseBodies: true,
  scenarios: {
    visitors: {
      executor: 'constant-arrival-rate',
      rate: 5000,
      timeUnit: '3m',
      duration: '3m',
      preAllocatedVUs: 80,
      maxVUs: 200,
    },
  },
  thresholds: {
    checks: ['rate==1'],
    dropped_iterations: ['count==0'],
  },
}

export default function () {
  const response = http.get(__ENV.EVENT_URL, { redirects: 0 })
  check(response, {
    'Страница события отвечает HTTP 200': (result) => result.status === 200,
  })
}
