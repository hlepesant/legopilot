export function formatDate(value) {
  if (!value) return '–'
  return new Date(value).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' })
}

export function organizationName(iri, organizations) {
  if (!iri) return '–'
  const organization = organizations.find((o) => iri.endsWith(`/organizations/${o.id}`))
  return organization ? organization.name : iri
}
