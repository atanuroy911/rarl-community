// Title pages of different styles (invented people) → what assets/slide-info.js should read.
// Usage: node tests/slide-info.mjs
import fs from 'node:fs';
const src = fs.readFileSync(new URL('../assets/slide-info.js', import.meta.url), 'utf8');
const {titleInfo, fromFileName} = await import('data:text/javascript;base64,' + Buffer.from(src).toString('base64'));

// Each line: [text, size, x, y]
const page = (...ls) => ({w: 960, h: 540, lines: ls.map(([t, s, x, y]) => ({t, s, x, y, r: x + t.length * s * .5}))});
const picture = page(), tag = ['Robotics • AI • Automation • Intelligent Systems', 20, 51, 260];
const agenda = page(['Agenda', 32, 50, 60], ['Background', 20, 50, 120], ['Results', 20, 50, 160]);
const cases = {
  'cover picture, then name | university': ['x.pdf', [picture, page(['SimBot: A Platform for', 24, 61, 107], ['Planning Robot Haircuts', 24, 61, 136], tag, ['Lena Hoffmann | University of Oulu, Finland', 23, 51, 314], ['[Date] | [Time & Time Zone] | Online', 15, 52, 357], ['SimBot | github.com/simbot/sim', 16, 240, 440])],
    [2, 'SimBot: A Platform for Planning Robot Haircuts', 'Lena Hoffmann', 'University of Oulu, Finland']],
  'speaker under the title, event name bigger': ['x.pdf', [picture, page(['Robotics in Chile: Ecosystems and', 20, 61, 94], ['Prospects', 20, 61, 118], ['Prof Mário Teles Rocha PhD', 20, 61, 166], ['Unital - Chile', 20, 61, 190], tag, ['2nd RARL International Webinar (RIW 2026)', 23, 51, 300], ['A Global Exchange of Ideas', 23, 51, 328])],
    [2, 'Robotics in Chile: Ecosystems and Prospects', 'Prof Mário Teles Rocha PhD', 'Unital - Chile']],
  'two people, same department': ['x.pdf', [picture, page(['Gas Sensor Design', 28, 51, 114], ['An overview of nanofibres.', 16, 41, 173], ['| Nadia Karimi', 16, 41, 244], ['M.Sc. Student, Department of Textiles, Tehran Polytechnic', 15, 41, 269], ['| Dr. Sara Amini', 15, 41, 296], ['Associate Professor, Department of Textiles, Tehran Polytechnic', 15, 41, 323])],
    [2, 'Gas Sensor Design', 'Nadia Karimi, Dr. Sara Amini', 'Department of Textiles, Tehran Polytechnic']],
  '"Title:" label, email, job title, reference': ['x.pdf', [picture, page(['Title:', 32, 346, 95], ['Internet of Things for Farms', 32, 70, 134], tag, ['Prof  Anil Deshmukh', 23, 53, 251], ['CEO & MD', 23, 53, 279], ['Pune Research Park Foundation, India', 23, 53, 306], ['anil@example.com', 23, 53, 334], ['Paper ref: A. Deshmukh, "Internet of Things for Farms," 2026', 16, 240, 444])],
    [2, 'Internet of Things for Farms', 'Prof Anil Deshmukh', 'Pune Research Park Foundation, India']],
  'product launch without a speaker': ['x.pdf', [page(['SSX 2027', 51, 54, 113], ['Smart Motor', 40, 54, 207], ['Asia Expo', 40, 54, 264], ['Connect the Physical', 16, 54, 407]), agenda], [1, 'SSX 2027: Smart Motor Asia Expo', '', '']],
  'centred academic title slide on page 1': ['x.pdf', [page(['Learning to Grasp Soft Objects', 40, 180, 180], ['with Tactile Feedback', 40, 260, 228], ['Jane Doe¹, John A. Roe² and Li Wei¹', 22, 300, 320], ['¹ Department of Robotics, University of Leeds', 16, 320, 360], ['² ETH Zurich', 16, 420, 385], ['ICRA Workshop, 12 May 2026', 14, 380, 440]), agenda],
    [1, 'Learning to Grasp Soft Objects with Tactile Feedback', 'Jane Doe, John A. Roe, Li Wei', 'Department of Robotics, University of Leeds, ETH Zurich']],
  '"Presented by" with affiliation after a comma': ['x.pdf', [page(['A DIGITAL TWIN FOR WELDING CELLS', 36, 60, 120], ['Presented by: Omar Haddad, Cairo University', 20, 60, 260], ['Supervisor meeting | 3 March 2026', 14, 60, 300])], [1, 'A DIGITAL TWIN FOR WELDING CELLS', 'Omar Haddad', 'Cairo University']],
  'name above the title': ['x.pdf', [page(['Dr. Emily Stone', 24, 60, 80], ['Imperial College London', 18, 60, 110], ['Why Drones Fall', 54, 60, 240])], [1, 'Why Drones Fall', 'Dr. Emily Stone', 'Imperial College London']],
  'paper with an abstract': ['x.pdf', [{w: 595, h: 842, lines: [['Sensor Fusion for Omni AGVs', 20, 120, 90], ['Ana Souza, Pedro Lima', 12, 220, 130], ['Universidade de Lisboa, Portugal', 10, 210, 148], ['Abstract', 11, 60, 190], ['We present a method for many robots by the authors.', 10, 60, 206]].map(([t, s, x, y]) => ({t, s, x, y, r: x + t.length * s * .5}))}],
    [1, 'Sensor Fusion for Omni AGVs', 'Ana Souza, Pedro Lima', 'Universidade de Lisboa, Portugal']],
  'only pictures': ['Talk04_Jane Doe - Soft robots.pdf', [picture, picture, picture], [1, 'Soft robots', 'Jane Doe', '']],
  'cover picture, then straight to the agenda': ['Talk05_Soft robots_RARL_webinar.pdf', [picture, agenda], [1, 'Soft robots', '', '']],
};
let bad = 0;
for (const [name, [file, pages, want]] of Object.entries(cases)) {
  const r = titleInfo(pages, file), got = [r.page, r.title, r.speaker, r.affiliation], ok = want.every((w, i) => w === null || w === got[i]);
  console.log((ok ? '  ok   ' : '  FAIL ') + name + (ok ? '' : '\n       want ' + JSON.stringify(want) + '\n       got  ' + JSON.stringify(got))); bad += !ok;
}
if (fromFileName('Talk02_Innovation in Brazil.pdf').title !== 'Innovation in Brazil') { console.log('  FAIL file name'); bad++; }
console.log(bad ? bad + ' failed' : 'All title-page checks passed.'); process.exit(bad ? 1 : 0);
