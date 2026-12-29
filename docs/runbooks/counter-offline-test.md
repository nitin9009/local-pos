# The counter's offline test (NFR-1, A6)

NFR-1 says: with the network off, the counter creates, prints and stores bills, and after reconnection every bill reaches the server **exactly once**. This runbook is the hands-on test for it. Run it on the reference PC before A9 signs Phase 2 off, and again on any PC model a shop will use.

The tests in `counter/src-tauri/src/device/push/tests.rs` already prove the exact cases: a push killed after the server stored it, a restored server, a batch too large, and a revoked PC. This run proves the same on real hardware, a real network and a real power cut.

## Before you start

- The counter app is installed (or built from `main`) on the PC, signed up and **approved** for its counter, with a cashier who has signed in **online on this PC within the last 7 days**. Only such a cashier can sign in offline.
- The receipt printer is chosen in the app, with paper in it.
- The PC's clock is right, and the app shows "Works offline until …" with a date at least a day ahead.
- Someone with `devices.manage` and `sales.view` has the back office open on another device: the **Devices** page and **Bills**, filtered to this counter.
- Paper and a pen for each bill's number and total.

## Steps

1. **Baseline.** On the Devices page, write down this counter's device's "Bills posted", "Bills waiting to post", "Bills held" and "Held for review". On Bills, write down how many bills the counter has and their total.
2. **Take the PC offline.** Unplug its network cable and turn Wi-Fi off. Within a minute, the counter's panel says "The server can't be reached. Items may be out of date until it can."
3. **Bill offline.** Sign in with the cashier's PIN: the panel says "Offline: checked on this PC". Make **5 bills**, cash, each saved and printed. Write down each number and total from the receipt.
4. **Cut the power.** Hold the PC's power button for 10 seconds, until it switches off (a laptop on battery doesn't stop when unplugged). Switch it back on, and open the counter app. Still offline, sign in again. "Last bill on this PC" is the 5th bill's number.
5. **Bill again.** Make **5 more bills** the same way, and write them down: 10 in all, numbered without a gap.
6. **Reconnect, then kill the app.** Plug the network back in (or turn Wi-Fi on). After about **20 seconds**, open Task Manager, find **Local POS Counter**, and choose **End task**. Bills go within a minute of the network coming back, so the app may be stopped before, during or after a send. The result must be the same whichever it was.
7. **Reopen and wait.** Open the app, sign in, and wait **2 minutes** without billing.
8. **Check the back office.** On the Devices page:
   - "Waiting on the PC" reads "0 entries not yet sent";
   - "Bills posted" is the baseline plus 10;
   - "Bills waiting to post", "Bills held" and "Held for review" are as in the baseline;
   - no "Needs attention".
9. **Check the bills.** On Bills for this counter: 10 more bills than the baseline. Each number you wrote down appears **exactly once**, with the total its receipt printed, and the total of all the counter's bills has grown by the sum of the 10.
10. **Optional, for the log.** The app's log (`%LOCALAPPDATA%\com.adaptiveenterprisesolutions.localpos.counter\logs\`, today's file) shows each "A batch reached the server" with the entries it carried. Two lines covering the same entries mean the kill came after the server stored them: the server answered the same and stored nothing twice. The log names no bill's contents.

If any check fails, stop. Don't revoke the PC or record its numbers. Leave it as it is, note the time and what the page shows, and keep the log file.

## Results

| Date | PC | App version | Steps 8 and 9 | By |
| --- | --- | --- | --- | --- |
| | | | | |
