// Questions attendees answer on their pass after checking in. Same shapes as Event::afterCheckInQuestions().
export const QUESTION_TYPES = [
  { value: 'yes_no', label: 'Yes or No' },
  { value: 'choice', label: 'Choose one' },
  { value: 'rating', label: 'Rating 1–5' },
  { value: 'text', label: 'Short answer' },
]
export const MAX_QUESTIONS = 10

// The ready-made pair, kept in photo_consent and gift_received so the desk and exports already show them.
export const STANDARD_QUESTIONS = [
  { id: 'photo', type: 'yes_no', label: 'Can photos of you at this event be posted on our social media?', label_km: 'តើយើងអាចបង្ហោះរូបថតរបស់អ្នកពីព្រឹត្តិការណ៍នេះ នៅលើបណ្ដាញសង្គមរបស់យើងបានទេ?', options: [], required: true, maps_to: 'photo_consent' },
  { id: 'gift', type: 'yes_no', label: 'Did you receive your gift?', label_km: 'តើអ្នកបានទទួលអំណោយរបស់អ្នកហើយឬនៅ?', options: [], required: true, maps_to: 'gift_received' },
]

export const newQuestion = () => ({ id: `q${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`, type: 'yes_no', label: '', label_km: '', options: [], required: true, maps_to: null })

/** An answer as people read it: Yes/No, the choice, "4 / 5", the text, or a dash. */
export const answerText = (question, value) => {
  if (value === null || value === undefined || value === '') return '—'
  if (question.type === 'yes_no') return value ? 'Yes' : 'No'
  if (question.type === 'rating') return `${value} / 5`
  return String(value)
}

/** Problems that stop the form builder from saving: [{ index, message }]. */
export const questionIssues = (questions = []) => questions.flatMap((question, index) => [
  !String(question.label || '').trim() && { index, message: `Question ${index + 1} needs its wording.` },
  question.type === 'choice' && (question.options || []).filter((option) => option.trim()).length < 2 && { index, message: `Question ${index + 1} needs at least two answers to choose from.` },
].filter(Boolean))
