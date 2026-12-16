// The approval chain a team's people sign, in order (backend: Team::AUTHORITIES).
export const AUTHORITIES = ['maker', 'checker', 'reviewer', 'verifier', 'approver']

const LABELS = { maker: 'Maker', checker: 'Checker', reviewer: 'Reviewer', verifier: 'Verifier', approver: 'Approver' }
const HINTS = {
  maker: 'Creates vouchers and budgets and sends them for approval',
  checker: 'Checks the figures first',
  reviewer: 'Reviews budgets',
  verifier: 'Verifies vouchers',
  approver: 'Gives the final approval',
}

export const authorityLabel = (authority) => LABELS[authority] || authority
export const authorityHint = (authority) => HINTS[authority] || ''

/** "CREFA · Verifier", "Operation · Maker, Checker". */
export const teamLine = (team) => `${team.name} · ${team.authorities.map(authorityLabel).join(', ')}`
