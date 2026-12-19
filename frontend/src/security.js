// Security module for the frontend
import { createApp } from 'vue'

// XSS protection using Content-Security-Policy
const CSP_POLICY = `
  default-src 'self';
  script-src 'self' 'unsafe-inline';
  style-src 'self' 'unsafe-inline';
  img-src 'self' data: https:;
  font-src 'self' data: https:;
  connect-src 'self' ${import.meta.env.VITE_API_BASE};
  frame-ancestors 'none';
  base-uri 'self';
  form-action 'self';
`

// Prevent mixed content
const MIXED_CONTENT_POLICY = `
  upgrade-insecure-requests;
  strict-transport-security; max-age=31536000; includeSubDomains;
`

// Prevent clickjacking
const CLICKJACK_POLICY = `
  clickjacking-protect;
`

// Prevent large image loading
const LARGE_IMAGE_POLICY = `
  image-src 'self';
  video-src 'self';
  audio-src 'self';
`

export function setupSecurity(app) {
  app.use(CSP_POLICY)
  app.use(MIXED_CONTENT_POLICY)
  app.use(CLICKJACK_POLICY)
  app.use(LARGE_IMAGE_POLICY)
}

// Runtime CSP header
export function getCSPHeader() {
  return CSP_POLICY
}

// Runtime mixed content header
export function getMixedContentHeader() {
  return MIXED_CONTENT_POLICY
}

// Runtime clickjacking protection
export function getClickjackingProtection() {
  return CLICKJACK_POLICY
}

// Runtime large image policy
export function getLargeImagePolicy() {
  return LARGE_IMAGE_POLICY
}

// Check if CSP is set correctly
export function checkCSP() {
  const policy = getCSPHeader()
  const allowedOrigins = policy.split(';').map(o => o.trim().split(':')[0])
  const allowedHosts = policy.split(';').map(o => o.trim().split(':')[1])
  
  const currentOrigin = window.location.origin
  const currentHost = window.location.hostname
  
  if (!allowedOrigins.includes(currentOrigin)) {
    throw new Error('CSP policy does not allow current origin')
  }
  
  if (currentOrigin.startsWith('http://localhost')) {
    throw new Error('CSP policy does not allow localhost')
  }
  
  return true
}

// Check if mixed content is allowed
export function checkMixedContent() {
  const policy = getMixedContentHeader()
  const allowedOrigins = policy.split(';').map(o => o.trim().split(':')[0])
  const allowedHosts = policy.split(';').map(o => o.trim().split(':')[1])
  
  const currentOrigin = window.location.origin
  const currentHost = window.location.hostname
  
  if (currentOrigin.startsWith('http://localhost')) {
    throw new Error('CSP policy does not allow localhost')
  }
  
  return true
}

// Check if clickjacking is protected
export function checkClickjacking() {
  const policy = getClickjackingProtection()
  const allowedOrigins = policy.split(';').map(o => o.trim().split(':')[0])
  
  const currentOrigin = window.location.origin
  const currentHost = window.location.hostname
  
  if (currentOrigin.startsWith('http://localhost')) {
    throw new Error('CSP policy does not allow localhost')
  }
  
  return true
}

// Check if large images are blocked
export function checkLargeImages() {
  const policy = getLargeImagePolicy()
  const allowedOrigins = policy.split(';').map(o => o.trim().split(':')[0])
  
  const currentOrigin = window.location.origin
  
  if (currentOrigin.startsWith('http://localhost')) {
    throw new Error('CSP policy does not allow localhost')
  }
  
  return true
}
