/* Desk calculator: maths, worked steps and screen. Built from the approved BOTG design; see inc/calculators-desk.php. */
(() => {

  function fmtMoney(n) {
    if (!isFinite(n)) { return '-'; }
    var sign = n < 0 ? '-' : '';
    return sign + '$' + Math.abs(n).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  function fmtNum(n, decimals) {
    if (!isFinite(n)) { return '-'; }
    return n.toLocaleString(undefined, { minimumFractionDigits: decimals || 0, maximumFractionDigits: decimals || 2 });
  }
  function fmtPercent(n) {
    if (!isFinite(n)) { return '-'; }
    return fmtNum(n, 1) + '%';
  }

  var CALCULATORS = {
    'break-even': function (f) {
      var margin = f.price_per_unit - f.variable_cost;
      var units = margin > 0 ? f.fixed_costs / margin : NaN;
      var unitsCeil = Math.ceil(units);
      return {
        units: isFinite(units) ? fmtNum(unitsCeil) + ' units' : 'Not achievable at this price',
        revenue: isFinite(units) ? fmtMoney(units * f.price_per_unit) : '-',
        summary: isFinite(units)
          ? 'Based on these numbers, you’d need to sell about ' + fmtNum(unitsCeil) + ' units (' + fmtMoney(units * f.price_per_unit) + ' in revenue) to cover your costs.'
          : 'Your variable cost is the same as or higher than your selling price, so break-even isn’t achievable at this price.'
      };
    },
    'burn-rate': function (f) {
      var netBurn = f.monthly_expenses - f.monthly_revenue;
      var runway = netBurn > 0 ? f.cash_balance / netBurn : NaN;
      return {
        net_burn: fmtMoney(netBurn) + ' / month',
        runway: netBurn <= 0 ? 'Cash flow positive' : fmtNum(runway, 1) + ' months',
        summary: netBurn <= 0
          ? 'You’re cash flow positive at these numbers - revenue covers expenses, so your runway isn’t limited by burn.'
          : 'At this rate, your cash reserves will last about ' + fmtNum(runway, 1) + ' months before running out.'
      };
    },
    'business-loan': function (f) {
      var r = (f.interest_rate / 100) / 12;
      var n = f.term_months;
      var payment = r === 0 ? f.loan_amount / n : f.loan_amount * (r * Math.pow(1 + r, n)) / (Math.pow(1 + r, n) - 1);
      var total = payment * n;
      return {
        monthly_payment: fmtMoney(payment),
        total_interest: fmtMoney(total - f.loan_amount),
        total_repayment: fmtMoney(total),
        summary: 'A ' + fmtMoney(f.loan_amount) + ' loan over ' + fmtNum(n) + ' months works out to about ' + fmtMoney(payment) + ' a month, ' + fmtMoney(total - f.loan_amount) + ' in total interest.'
      };
    },
    'business-value': function (f) {
      return {
        value_low: fmtMoney(f.annual_profit * Math.max(0, f.multiple - 0.5)),
        value_mid: fmtMoney(f.annual_profit * f.multiple),
        value_high: fmtMoney(f.annual_profit * (f.multiple + 0.5)),
        summary: 'At a ' + fmtNum(f.multiple, 1) + 'x multiple, this business is roughly worth ' + fmtMoney(f.annual_profit * f.multiple) + '.'
      };
    },
    'current-ratio': function (f) {
      var ratio = f.current_liabilities > 0 ? f.current_assets / f.current_liabilities : NaN;
      var reading = 'At risk - liabilities exceed assets';
      if (ratio >= 2) { reading = 'Strong - healthy buffer'; }
      else if (ratio >= 1.5) { reading = 'Good'; }
      else if (ratio >= 1) { reading = 'OK, but tight'; }
      return {
        ratio: isFinite(ratio) ? fmtNum(ratio, 2) : '-',
        reading: isFinite(ratio) ? reading : '-',
        summary: isFinite(ratio)
          ? 'Your current ratio is ' + fmtNum(ratio, 2) + ' - ' + reading.charAt(0).toLowerCase() + reading.slice(1) + '.'
          : 'Enter your current liabilities to see a result.'
      };
    },
    'discount': function (f) {
      var discounted = f.original_price * (1 - f.discount_percent / 100);
      var marginBefore = f.original_price > 0 ? ((f.original_price - f.cost_per_unit) / f.original_price) * 100 : NaN;
      var marginAfter = discounted > 0 ? ((discounted - f.cost_per_unit) / discounted) * 100 : NaN;
      return {
        discounted_price: fmtMoney(discounted),
        margin_before: fmtPercent(marginBefore),
        margin_after: fmtPercent(marginAfter),
        summary: 'A ' + fmtNum(f.discount_percent, 0) + '% discount drops the price to ' + fmtMoney(discounted) + ', taking your margin from ' + fmtPercent(marginBefore) + ' to ' + fmtPercent(marginAfter) + '.'
      };
    },
    'equipment-loan-lease': function (f) {
      var r = (f.loan_rate / 100) / 12;
      var n = f.loan_term_months;
      var loanPayment = r === 0 ? f.equipment_cost / n : f.equipment_cost * (r * Math.pow(1 + r, n)) / (Math.pow(1 + r, n) - 1);
      var loanTotal = loanPayment * n;
      var leaseTotal = f.lease_monthly_payment * f.lease_term_months;
      var verdict = loanTotal === leaseTotal ? 'Same total cost' : (loanTotal < leaseTotal ? 'Loan is cheaper overall' : 'Lease is cheaper overall');
      return {
        loan_total: fmtMoney(loanTotal),
        lease_total: fmtMoney(leaseTotal),
        verdict: verdict,
        summary: verdict + ' - the loan totals ' + fmtMoney(loanTotal) + ' versus ' + fmtMoney(leaseTotal) + ' for the lease over their terms.'
      };
    },
    'gross-profit-break-even': function (f) {
      var revenue = f.gross_margin_percent > 0 ? f.fixed_costs / (f.gross_margin_percent / 100) : NaN;
      return {
        revenue: isFinite(revenue) ? fmtMoney(revenue) : '-',
        summary: isFinite(revenue)
          ? 'You need about ' + fmtMoney(revenue) + ' in revenue to cover your fixed costs at a ' + fmtNum(f.gross_margin_percent, 0) + '% gross margin.'
          : 'Enter a gross margin above 0% to see a result.'
      };
    },
    'product-pricing': function (f) {
      var price = f.desired_margin_percent < 100 ? f.cost_per_unit / (1 - f.desired_margin_percent / 100) : NaN;
      var markup = f.cost_per_unit > 0 && isFinite(price) ? ((price - f.cost_per_unit) / f.cost_per_unit) * 100 : NaN;
      return {
        selling_price: isFinite(price) ? fmtMoney(price) : '-',
        markup_percent: isFinite(markup) ? fmtPercent(markup) : '-',
        summary: isFinite(price)
          ? 'To hit a ' + fmtNum(f.desired_margin_percent, 0) + '% margin on a ' + fmtMoney(f.cost_per_unit) + ' cost, price this at ' + fmtMoney(price) + '.'
          : 'Keep the desired margin under 100% to see a result.'
      };
    },
    'profit-improvement': function (f) {
      var currentProfit = f.current_revenue - f.current_costs;
      var newRevenue = f.current_revenue * (1 + f.price_increase_percent / 100) * (1 + f.volume_increase_percent / 100);
      var newCosts = f.current_costs * (1 - f.cost_reduction_percent / 100) * (1 + f.volume_increase_percent / 100);
      var newProfit = newRevenue - newCosts;
      var change = newProfit - currentProfit;
      return {
        current_profit: fmtMoney(currentProfit),
        new_profit: fmtMoney(newProfit),
        profit_change: fmtMoney(change) + (currentProfit !== 0 ? ' (' + fmtPercent((change / Math.abs(currentProfit)) * 100) + ')' : ''),
        summary: 'Those changes together move profit from ' + fmtMoney(currentProfit) + ' to ' + fmtMoney(newProfit) + ' - a ' + (change >= 0 ? 'gain' : 'drop') + ' of ' + fmtMoney(Math.abs(change)) + '.'
      };
    },
    'start-up-costs': function (f) {
      var total = f.equipment + f.inventory + f.licensing + f.marketing + f.working_capital + f.other;
      return {
        total: fmtMoney(total),
        summary: 'Launching with these figures will cost roughly ' + fmtMoney(total) + ' in total.'
      };
    },
    'gst': function (f) {
      var gst, result;
      if (f.direction === 'remove') {
        gst = f.amount - (f.amount / 1.1);
        result = f.amount - gst;
        return {
          gst_amount: fmtMoney(gst),
          result: fmtMoney(result),
          summary: fmtMoney(f.amount) + ' includes ' + fmtMoney(gst) + ' GST, leaving ' + fmtMoney(result) + ' excluding GST.'
        };
      }
      gst = f.amount * 0.1;
      result = f.amount + gst;
      return {
        gst_amount: fmtMoney(gst),
        result: fmtMoney(result),
        summary: fmtMoney(f.amount) + ' plus 10% GST (' + fmtMoney(gst) + ') comes to ' + fmtMoney(result) + '.'
      };
    },
    'credit-card-repayment': function (f) {
      var balance = f.balance;
      var monthlyRate = (f.apr / 100) / 12;
      var payment = f.monthly_payment;
      var months = 0;
      var totalPaid = 0;
      if (payment <= balance * monthlyRate) {
        return {
          months: 'Never - payment too low to cover interest',
          total_interest: '-',
          total_paid: '-',
          summary: 'At ' + fmtMoney(payment) + ' a month, your payment doesn’t even cover the interest being charged - the balance will keep growing. Increase the monthly payment to pay it off.'
        };
      }
      while (balance > 0 && months < 600) {
        var interest = balance * monthlyRate;
        var principal = Math.min(payment - interest, balance);
        balance -= principal;
        totalPaid += principal + interest;
        months++;
      }
      return {
        months: fmtNum(months) + ' months',
        total_interest: fmtMoney(totalPaid - f.balance),
        total_paid: fmtMoney(totalPaid),
        summary: 'Paying ' + fmtMoney(payment) + ' a month clears this balance in ' + fmtNum(months) + ' months, costing ' + fmtMoney(totalPaid - f.balance) + ' in interest.'
      };
    },
    'retirement-savings': function (f) {
      var r = (f.annual_return_percent / 100) / 12;
      var n = f.years * 12;
      var fv = r === 0
        ? f.current_savings + f.monthly_contribution * n
        : f.current_savings * Math.pow(1 + r, n) + f.monthly_contribution * ((Math.pow(1 + r, n) - 1) / r);
      return {
        future_value: fmtMoney(fv),
        summary: 'At this contribution rate and return, you’re projected to have about ' + fmtMoney(fv) + ' after ' + fmtNum(f.years) + ' years.'
      };
    },
    'retirement-drawdown': function (f) {
      var balance = f.savings_balance;
      var rate = f.annual_return_percent / 100;
      var withdrawal = f.annual_withdrawal;
      if (withdrawal <= balance * rate) {
        return {
          years: 'Indefinitely - withdrawals stay under investment growth',
          summary: 'Your annual withdrawal is lower than what this balance earns in growth each year, so it won’t run out at this rate.'
        };
      }
      var years = 0;
      while (balance > 0 && years < 100) {
        balance = balance * (1 + rate) - withdrawal;
        years++;
      }
      return {
        years: fmtNum(years) + ' years',
        summary: 'Withdrawing ' + fmtMoney(withdrawal) + ' a year, this balance is projected to last about ' + fmtNum(years) + ' years.'
      };
    },
    'savings-future-value': function (f) {
      var r = (f.annual_rate_percent / 100) / 12;
      var n = f.years * 12;
      var fv = r === 0
        ? f.initial_deposit + f.monthly_deposit * n
        : f.initial_deposit * Math.pow(1 + r, n) + f.monthly_deposit * ((Math.pow(1 + r, n) - 1) / r);
      var contributions = f.initial_deposit + f.monthly_deposit * n;
      return {
        future_value: fmtMoney(fv),
        total_contributions: fmtMoney(contributions),
        total_interest: fmtMoney(fv - contributions),
        summary: 'After ' + fmtNum(f.years) + ' years you’re projected to have ' + fmtMoney(fv) + ', including ' + fmtMoney(fv - contributions) + ' in interest earned.'
      };
    }
  };

if (typeof module !== 'undefined') { module.exports = CALCULATORS; }

/* "How it is worked out": each step with the visitor's own numbers. Same maths as calc-math.js. */
const CALC_STEPS = (() => {
  const m = n => (n < 0 ? '-$' : '$') + Math.abs(n).toLocaleString('en-AU', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const n = (x, d = 4) => Number(x).toLocaleString('en-AU', { maximumFractionDigits: d });
  const repay = (amount, rate, months) => { const r = rate / 100 / 12; return r === 0 ? amount / months : amount * (r * Math.pow(1 + r, months)) / (Math.pow(1 + r, months) - 1); };
  const loanSteps = (amount, rate, months) => {
    const r = rate / 100 / 12, p = repay(amount, rate, months);
    return r === 0 ? [['Monthly repayment', m(amount) + ' ÷ ' + n(months) + ' = ' + m(p)]]
      : [['Monthly rate', n(rate) + '% ÷ 12 = ' + n(r * 100) + '%'],
         ['Growth over the term', '(1 + ' + n(r, 6) + ') to the power of ' + n(months) + ' = ' + n(Math.pow(1 + r, months))],
         ['Monthly repayment', m(amount) + ' × ' + n(r, 6) + ' × ' + n(Math.pow(1 + r, months)) + ' ÷ (' + n(Math.pow(1 + r, months)) + ' − 1) = ' + m(p)]];
  };
  const growth = (start, monthly, years, rate) => {
    const r = rate / 100 / 12, k = years * 12, g = Math.pow(1 + r, k);
    const a = start * g, b = r === 0 ? monthly * k : monthly * ((g - 1) / r);
    return [['Months', n(years) + ' years × 12 = ' + n(k)], ['Monthly rate', n(rate) + '% ÷ 12 = ' + n(r * 100) + '%'],
      ['Starting money grows to', m(start) + ' × ' + n(g) + ' = ' + m(a)], ['Monthly deposits grow to', r === 0 ? m(monthly) + ' × ' + n(k) + ' = ' + m(b) : m(monthly) + ' × (' + n(g) + ' − 1) ÷ ' + n(r, 6) + ' = ' + m(b)],
      ['Total', m(a) + ' + ' + m(b) + ' = ' + m(a + b)]];
  };
  return {
    'gst': f => f.direction === 'remove'
      ? [['Price without GST', m(f.amount) + ' ÷ 1.1 = ' + m(f.amount / 1.1)], ['GST (1/11 of the price)', m(f.amount) + ' ÷ 11 = ' + m(f.amount / 11)]]
      : [['GST', m(f.amount) + ' × 10% = ' + m(f.amount * .1)], ['Price with GST', m(f.amount) + ' + ' + m(f.amount * .1) + ' = ' + m(f.amount * 1.1)]],
    'break-even': f => { const d = f.price_per_unit - f.variable_cost; return d <= 0 ? [['Margin on each', m(f.price_per_unit) + ' − ' + m(f.variable_cost) + ' = ' + m(d) + ', so each sale adds nothing']]
      : [['Margin on each', m(f.price_per_unit) + ' − ' + m(f.variable_cost) + ' = ' + m(d)], ['Units to sell', m(f.fixed_costs) + ' ÷ ' + m(d) + ' = ' + n(f.fixed_costs / d, 2) + ', rounded up to ' + n(Math.ceil(f.fixed_costs / d))],
         ['Revenue', n(f.fixed_costs / d, 2) + ' × ' + m(f.price_per_unit) + ' = ' + m(f.fixed_costs / d * f.price_per_unit)]]; },
    'product-pricing': f => { const s = 1 - f.desired_margin_percent / 100; if (s <= 0) return [['Margin', 'Must be under 100%']]; const p = f.cost_per_unit / s;
      return [['Cost share of the price', '100% − ' + n(f.desired_margin_percent) + '% = ' + n(s * 100) + '%'], ['Selling price', m(f.cost_per_unit) + ' ÷ ' + n(s) + ' = ' + m(p)],
        ['Profit on each', m(p) + ' − ' + m(f.cost_per_unit) + ' = ' + m(p - f.cost_per_unit)], ['Markup on cost', m(p - f.cost_per_unit) + ' ÷ ' + m(f.cost_per_unit) + ' = ' + n((p - f.cost_per_unit) / f.cost_per_unit * 100, 1) + '%'],
        ['Check the margin', m(p - f.cost_per_unit) + ' ÷ ' + m(p) + ' = ' + n((p - f.cost_per_unit) / p * 100, 1) + '%']]; },
    'discount': f => { const p = f.original_price * (1 - f.discount_percent / 100);
      return [['Discounted price', m(f.original_price) + ' × (100% − ' + n(f.discount_percent) + '%) = ' + m(p)],
        ['Margin before', '(' + m(f.original_price) + ' − ' + m(f.cost_per_unit) + ') ÷ ' + m(f.original_price) + ' = ' + n((f.original_price - f.cost_per_unit) / f.original_price * 100, 1) + '%'],
        ['Margin after', '(' + m(p) + ' − ' + m(f.cost_per_unit) + ') ÷ ' + m(p) + ' = ' + n((p - f.cost_per_unit) / p * 100, 1) + '%']]; },
    'gross-profit-break-even': f => [['Break-even revenue', m(f.fixed_costs) + ' ÷ ' + n(f.gross_margin_percent) + '% = ' + m(f.fixed_costs / (f.gross_margin_percent / 100))]],
    'profit-improvement': f => { const rev = f.current_revenue * (1 + f.price_increase_percent / 100) * (1 + f.volume_increase_percent / 100), cost = f.current_costs * (1 - f.cost_reduction_percent / 100) * (1 + f.volume_increase_percent / 100);
      return [['Profit now', m(f.current_revenue) + ' − ' + m(f.current_costs) + ' = ' + m(f.current_revenue - f.current_costs)],
        ['New revenue', m(f.current_revenue) + ' × (1 + ' + n(f.price_increase_percent) + '%) × (1 + ' + n(f.volume_increase_percent) + '%) = ' + m(rev)],
        ['New costs', m(f.current_costs) + ' × (1 − ' + n(f.cost_reduction_percent) + '%) × (1 + ' + n(f.volume_increase_percent) + '%) = ' + m(cost)], ['New profit', m(rev) + ' − ' + m(cost) + ' = ' + m(rev - cost)]]; },
    'start-up-costs': f => { const v = [f.equipment, f.inventory, f.licensing, f.marketing, f.working_capital, f.other]; return [['Add them up', v.map(m).join(' + ') + ' = ' + m(v.reduce((a, b) => a + b, 0))]]; },
    'burn-rate': f => { const b = f.monthly_expenses - f.monthly_revenue; return [['Net burn a month', m(f.monthly_expenses) + ' − ' + m(f.monthly_revenue) + ' = ' + m(b)]].concat(b > 0 ? [['Runway', m(f.cash_balance) + ' ÷ ' + m(b) + ' = ' + n(f.cash_balance / b, 1) + ' months']] : []); },
    'current-ratio': f => (f.current_liabilities > 0 ? [['Current ratio', m(f.current_assets) + ' ÷ ' + m(f.current_liabilities) + ' = ' + n(f.current_assets / f.current_liabilities, 2)], ['How to read it', '2 or more is strong, 1.5 good, 1 tight, under 1 at risk']] : []),
    'business-value': f => [['Estimate', m(f.annual_profit) + ' × ' + n(f.multiple) + ' = ' + m(f.annual_profit * f.multiple)], ['Low', m(f.annual_profit) + ' × ' + n(Math.max(0, f.multiple - .5)) + ' = ' + m(f.annual_profit * Math.max(0, f.multiple - .5))],
      ['High', m(f.annual_profit) + ' × ' + n(f.multiple + .5) + ' = ' + m(f.annual_profit * (f.multiple + .5))]],
    'business-loan': f => { const p = repay(f.loan_amount, f.interest_rate, f.term_months); return loanSteps(f.loan_amount, f.interest_rate, f.term_months).concat([['Total repaid', m(p) + ' × ' + n(f.term_months) + ' = ' + m(p * f.term_months)], ['Total interest', m(p * f.term_months) + ' − ' + m(f.loan_amount) + ' = ' + m(p * f.term_months - f.loan_amount)]]); },
    'equipment-loan-lease': f => { const p = repay(f.equipment_cost, f.loan_rate, f.loan_term_months); return loanSteps(f.equipment_cost, f.loan_rate, f.loan_term_months).concat([['Loan total', m(p) + ' × ' + n(f.loan_term_months) + ' = ' + m(p * f.loan_term_months)], ['Lease total', m(f.lease_monthly_payment) + ' × ' + n(f.lease_term_months) + ' = ' + m(f.lease_monthly_payment * f.lease_term_months)]]); },
    'credit-card-repayment': f => { const i = f.balance * f.apr / 1200; return [['Interest in month 1', m(f.balance) + ' × ' + n(f.apr) + '% ÷ 12 = ' + m(i)]].concat(f.monthly_payment > i
      ? [['Paid off the balance in month 1', m(f.monthly_payment) + ' − ' + m(i) + ' = ' + m(f.monthly_payment - i)], ['Then', 'The same steps repeat on the smaller balance each month until it reaches $0']]
      : [['Why it never clears', m(f.monthly_payment) + ' does not cover ' + m(i) + ' of interest']]); },
    'savings-future-value': f => growth(f.initial_deposit, f.monthly_deposit, f.years, f.annual_rate_percent).concat([['You deposited', m(f.initial_deposit) + ' + ' + m(f.monthly_deposit) + ' × ' + n(f.years * 12) + ' = ' + m(f.initial_deposit + f.monthly_deposit * f.years * 12)]]),
    'retirement-savings': f => growth(f.current_savings, f.monthly_contribution, f.years, f.annual_return_percent),
    'retirement-drawdown': f => { const e = f.savings_balance * f.annual_return_percent / 100; return [['Growth in year 1', m(f.savings_balance) + ' × ' + n(f.annual_return_percent) + '% = ' + m(e)],
      ['End of year 1', m(f.savings_balance) + ' + ' + m(e) + ' − ' + m(f.annual_withdrawal) + ' = ' + m(f.savings_balance + e - f.annual_withdrawal)],
      ['Then', f.annual_withdrawal <= e ? 'Growth covers the withdrawal, so the balance does not run out' : 'The same steps repeat each year until the balance reaches $0']]; }
  };
})();
if (typeof module !== 'undefined') { module.exports = CALC_STEPS; }

(() => {
  const root = document.getElementById('calc-data');
  if (!root) return;
  const cfg = JSON.parse(root.textContent), list = cfg.calculators;
  const $ = s => document.querySelector(s);
  const machine = $('.calc-machine'), tape = $('.calc-tape'), picker = $('.calc-picker'), choice = $('.calc-choice'), keys = $('.calc-keys');
  const still = matchMedia('(prefers-reduced-motion: reduce)').matches;
  let calc, i, values, typed, done, touched = false;

  const money = n => '$' + Number(n).toLocaleString('en-AU', { maximumFractionDigits: 2 });
  const show = (f, v) => f.u === 'choice' ? (v === 'remove' ? 'Remove GST' : 'Add GST')
    : f.u === '$' ? money(v) : Number(v).toLocaleString('en-AU') + (f.u === '%' || f.u === 'x' ? f.u : '');

  function print(label, value, cls) {
    const row = document.createElement('p');
    if (cls) row.className = cls;
    const a = document.createElement('span'), b = document.createElement('b');
    a.textContent = label; b.textContent = value; row.append(a, b); tape.append(row);
    if (!still) row.animate([{ opacity: 0, transform: 'translateY(-10px)' }, { opacity: 1, transform: 'none' }], { duration: 280, easing: 'ease-out' });
    tape.scrollTop = done ? 0 : tape.scrollHeight;
  }

  function screen() {
    const f = calc.fields[i];
    const isChoice = !done && f.u === 'choice';
    choice.hidden = !isChoice; keys.classList.toggle('is-waiting', isChoice);
    if (done) return;
    $('.calc-step').textContent = 'Question ' + (i + 1) + ' of ' + calc.fields.length;
    $('.calc-prompt').textContent = f.l;
    const out = $('.calc-screen');
    out.classList.toggle('is-example', typed === '');
    out.textContent = isChoice ? 'Choose one' : (typed === '' ? show(f, f.v) : (f.u === '$' ? '$' : '') + typed + (f.u === '%' || f.u === 'x' ? f.u : ''));
    $('.calc-hint').textContent = isChoice ? '' : typed === '' ? 'Example shown. Type your own, or press = to use it.' : 'Press = when done';
  }

  function finish() {
    done = true;
    const result = CALCULATORS[calc.id](values);
    print('', '', 'rule');
    calc.outputs.forEach(o => print(o.l, result[o.k], 'total'));
    print('', result.summary, 'note');
    const steps = CALC_STEPS[calc.id](values);
    if (steps.length) {
      print('', '', 'rule');
      print('HOW IT IS WORKED OUT', '', 'head');
      steps.forEach((s, k) => print((k + 1) + '. ' + s[0], s[1], 'step'));
    }
    $('.calc-step').textContent = 'Done';
    $('.calc-prompt').textContent = calc.outputs[0].l;
    const out = $('.calc-screen'); out.classList.remove('is-example'); out.textContent = result[calc.outputs[0].k];
    $('.calc-hint').textContent = 'Press C to try other numbers';
    choice.hidden = true; keys.classList.remove('is-waiting');
  }

  function answer(v) {
    const f = calc.fields[i];
    values[f.k] = v;
    print(f.l, show(f, v));
    typed = '';
    if (++i < calc.fields.length) screen(); else finish();
  }

  function reset() {
    i = 0; values = {}; typed = ''; done = false; tape.textContent = '';
    print(calc.title.toUpperCase(), '', 'head');
    screen();
  }

  function select(c) {
    calc = c;
    picker.querySelectorAll('button').forEach(b => b.setAttribute('aria-selected', b.dataset.id === c.id));
    const dl = $('.calc-dl');
    dl.dataset.calcFile = c.file;
    dl.dataset.tool = c.title;
    if (touched) history.replaceState(null, '', '#' + c.id);
    reset();
  }

  function press(k) {
    if (k === 'clear') { if (done || typed === '') reset(); else { typed = ''; screen(); } return; }
    if (k === 'prev') {
      if (i === 0) return;
      const to = i - 1; const keep = Object.assign({}, values);
      reset(); for (let n = 0; n < to; n++) answer(keep[calc.fields[n].k]);
      return;
    }
    if (done || calc.fields[i].u === 'choice') return;
    if (k === 'enter') { answer(typed === '' || typed === '.' ? calc.fields[i].v : parseFloat(typed)); return; }
    if (k === 'back') typed = typed.slice(0, -1);
    else if (k === '.') { if (!typed.includes('.')) typed = (typed || '0') + '.'; }
    else if ((typed + k).length <= 12) typed = typed === '0' || (typed === '' && k === '00') ? String(+k) : typed + k;
    screen();
  }

  ['Business', 'Money'].forEach(group => {
    const h = document.createElement('p'); h.textContent = group === 'Money' ? 'Loans and savings' : 'Your business'; picker.append(h);
    const row = document.createElement('div'); picker.append(row);
    list.filter(c => c.group === group).forEach(c => {
      const b = document.createElement('button'); b.type = 'button'; b.role = 'tab'; b.dataset.id = c.id;
      const t = document.createElement('strong'), q = document.createElement('small'); t.textContent = c.title; q.textContent = c.q; b.append(t, q);
      b.addEventListener('click', () => { touched = true; select(c); machine.scrollIntoView({ block: 'nearest', behavior: still ? 'auto' : 'smooth' }); });
      row.append(b);
    });
  });

  keys.addEventListener('click', e => { const b = e.target.closest('button'); if (b) press(b.dataset.key); });
  choice.addEventListener('click', e => { const b = e.target.closest('button'); if (b) answer(b.dataset.choice); });
  $('.calc-again').addEventListener('click', reset);
  machine.addEventListener('keydown', e => {
    if (e.target.tagName === 'BUTTON' && e.key === 'Enter') return;
    const k = e.key === 'Enter' || e.key === '=' ? 'enter' : e.key === 'Backspace' ? 'back' : e.key === 'Escape' || e.key.toLowerCase() === 'c' ? 'clear' : /^[0-9.]$/.test(e.key) ? e.key : null;
    if (!k || e.ctrlKey || e.metaKey) return;
    e.preventDefault(); press(k);
    const key = keys.querySelector('[data-key="' + k + '"]');
    if (key) { key.classList.add('is-down'); setTimeout(() => key.classList.remove('is-down'), 120); }
  });

  /* Ask for a name, email and newsletter consent before the first download. The server signs people up,
     then returns a pass that is remembered on this device. */
  const gate = $('.tk-gate'), form = gate.querySelector('form'), button = form.querySelector('[type=submit]');
  const error = gate.querySelector('.tk-error');
  const STORE = 'weavit-calc-pass';
  let wanted = null;
  const pass = {
    get() { try { const p = JSON.parse(localStorage.getItem(STORE)); return p && p.until * 1000 > Date.now() ? p.pass : ''; } catch (e) { return ''; } },
    set(p) { try { localStorage.setItem(STORE, JSON.stringify(p)); } catch (e) {} }
  };
  const fail = message => { error.textContent = message; error.hidden = !message; };
  const download = (file, key) => { location.href = cfg.file + (cfg.file.includes('?') ? '&' : '?') + 'weavit_calc_file=' + encodeURIComponent(file) + '&pass=' + encodeURIComponent(key); };
  document.addEventListener('click', e => {
    const link = e.target.closest('[data-calc-file]');
    if (!link) return;
    e.preventDefault(); wanted = link;
    if (pass.get()) { download(link.dataset.calcFile, pass.get()); return; }
    gate.querySelector('.tk-name').textContent = link.dataset.tool + ', Excel file';
    fail(''); gate.showModal();
  });
  gate.querySelector('.tk-x').addEventListener('click', () => gate.close());
  form.addEventListener('submit', async e => {
    e.preventDefault();
    const { name, email, news, website } = form.elements;
    const problem = email.value.trim() === '' || !email.checkValidity() ? [email, 'Please enter a valid email address.']
      : !news.checked ? [news, 'Please tick the newsletter box to download.'] : null;
    fail(problem ? problem[1] : '');
    if (problem) { problem[0].focus(); return; }
    button.disabled = true;
    try {
      const res = await fetch(cfg.rest, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ name: form.elements.name.value, email: email.value.trim(), news: true, website: website.value, file: wanted.dataset.calcFile }) });
      const data = await res.json();
      if (!res.ok) throw new Error(data.message);
      pass.set(data); gate.close(); download(wanted.dataset.calcFile, data.pass);
      document.dispatchEvent(new CustomEvent('weavit:calculator-download', { detail: { file: wanted.dataset.calcFile } }));
    } catch (err) {
      fail(err.message || 'Something went wrong. Please try again.');
    } finally { button.disabled = false; }
  });

  select(list.find(c => '#' + c.id === location.hash) || list.find(c => c.id === cfg.start) || list[0]);
})();

})();
