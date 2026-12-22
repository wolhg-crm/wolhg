import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import vm from "node:vm";

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "../..");
const source = fs.readFileSync(path.join(root, "public/assets/app.js"), "utf8");
const start = source.indexOf("function attendanceSwipeDecision");
const end = source.indexOf("function syncAttendanceDeckFromList");
if (start < 0 || end < 0 || end <= start) {
  console.error("Could not locate attendance swipe helpers in app.js");
  process.exit(1);
}

const helpers = source.slice(start, end);
const sandbox = { console };
vm.createContext(sandbox);
vm.runInContext(helpers, sandbox);

const { attendanceSwipeDecision, attendanceDeckProgress } = sandbox;

function assert(condition, message) {
  if (!condition) {
    console.error(message);
    process.exit(1);
  }
}

// TC1: right swipe means present
assert(attendanceSwipeDecision(80) === "present", "TC1 failed: threshold right is present");
assert(attendanceSwipeDecision(140) === "present", "TC1 failed: long right swipe is present");

// TC2: left swipe means absent
assert(attendanceSwipeDecision(-80) === "absent", "TC2 failed: threshold left is absent");
assert(attendanceSwipeDecision(-120) === "absent", "TC2 failed: long left swipe is absent");

// TC3: short movement is not a decision
assert(attendanceSwipeDecision(0) === null, "TC3 failed: zero delta is not a decision");
assert(attendanceSwipeDecision(79) === null, "TC3 failed: short right swipe stays undecided");
assert(attendanceSwipeDecision(-79) === null, "TC3 failed: short left swipe stays undecided");

// TC4: custom threshold
assert(attendanceSwipeDecision(40, 40) === "present", "TC4 failed: custom threshold");

// TC5: progress counts decided and present cards
const cards = [
  { dataset: { status: "present" } },
  { dataset: { status: "absent" } },
  { dataset: { status: "" } },
  { dataset: { status: "present" } },
];
const progress = attendanceDeckProgress(cards);
assert(progress.total === 4, "TC5 failed: total");
assert(progress.decided === 3, "TC5 failed: decided");
assert(progress.present === 2, "TC5 failed: present");
assert(progress.remaining === 1, "TC5 failed: remaining");

console.log("attendance-swipe-verify: ok");
