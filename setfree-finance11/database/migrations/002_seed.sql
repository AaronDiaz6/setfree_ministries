-- Seed: structure only (no financial records, no figures). Derived from Finance_Template.xlsx.

INSERT INTO organization (id, name, currency) VALUES (1, 'SETFREE MINISTRIES EA', 'UGX');

-- Classes (School Fees Payment worksheet blocks)
INSERT INTO classes (name, sort_order) VALUES
 ('Baby Class',1),('Middle',2),('Top',3),('P.1',4),('P.2',5),('P.3',6),('P.4',7),('P.5',8),('P.6',9),('P.7',10);

-- Chart of accounts
INSERT INTO accounts (code, name, type, is_cash, is_system) VALUES
 ('1010','Cash on Hand','asset',true,true),
 ('1020','Bank Account','asset',true,true),
 ('1030','Mobile Money','asset',true,true),
 ('1100','School Fees Receivable','asset',false,true),
 ('1300','Staff Advances and Loans Receivable','asset',false,true),
 ('2010','Accounts Payable (Creditors)','liability',false,true),
 ('2100','PAYE Payable','liability',false,true),
 ('2110','NSSF Payable','liability',false,true),
 ('2120','Local Service Tax Payable','liability',false,true),
 ('2130','Staff Savings Payable','liability',false,true),
 ('3010','Accumulated Fund','equity',false,true),
 ('4010','School Fees','income',false,true),
 ('4020','Admissions','income',false,true),
 ('4030','Uniform','income',false,true),
 ('4040','Sweater','income',false,true),
 ('4050','Medical','income',false,true),
 ('4060','P.7 Registration','income',false,true),
 ('4100','Donors - Setfree Ministries EA','income',false,true),
 ('4110','Well Wishers','income',false,true),
 ('4120','Other Income','income',false,true);

-- Income categories (Income and Expenditure + Other Income worksheets)
INSERT INTO income_categories (code, name, grp, account_id)
SELECT v.code, v.name, v.grp, a.id FROM (VALUES
 ('INC-ADM','Admissions','school','4020'),
 ('INC-UNI','Uniform','school','4030'),
 ('INC-SWE','Sweater','school','4040'),
 ('INC-MED','Medical','school','4050'),
 ('INC-P7R','P.7 Registration','school','4060'),
 ('INC-DON','Donors - Setfree Ministries EA','donation','4100'),
 ('INC-WW','Well wishers','donation','4110'),
 ('INC-OTH','Others','other','4120')
) v(code, name, grp, acct) JOIN accounts a ON a.code = v.acct;

-- Expense heads (Detailed Expenses worksheet). Account code = '5' || head code (e.g. 100 -> 5100)
INSERT INTO accounts (code, name, type, is_system)
SELECT '5' || v.code, v.name, 'expense', true FROM (VALUES
 ('100','Salaries'),('110','Statutory Deductions'),('120','Penalties'),('130','Food/Meals/Welfare'),
 ('140','Scholastic materials'),('150','Medical Expenses'),('160','Construction'),('170','Communications'),
 ('180','School Purchases'),('190','PTA Expenses'),('200','Travels/Transport'),('210','Visitor''s Expenses'),
 ('220','Repairs and Maintenance'),('230','Bank charges'),('240','Administration Costs'),('250','Utilities'),
 ('260','Garden Tools'),('270','Rent'),('280','Compound Restoration'),('290','Other Expenses')
) v(code, name);

INSERT INTO expense_heads (code, name, account_id)
SELECT substr(a.code, 2), a.name, a.id FROM accounts a WHERE a.type = 'expense' AND a.code ~ '^5[0-9]{3}$';

-- Sub-items per head, as listed in the workbook
INSERT INTO expense_items (head_id, name)
SELECT h.id, v.item FROM (VALUES
 ('100','Salaries'),('100','Allowances'),('100','Overtime'),('100','None teaching staff'),
 ('110','NSSF'),('110','PAYE'),('110','LST'),
 ('120','URA'),('120','NSSF'),
 ('130','Posho'),('130','Rice'),('130','Beans'),('130','Beef'),('130','Firewood'),
 ('130','Spices/ingredients'),('130','Sugar'),('130','Tea Leaves'),
 ('140','Textbooks'),('140','Chalk'),('140','Pens'),('140','Scheme books'),('140','Manila papers'),
 ('140','Markers'),('140','Others'),
 ('160','Architectural consultations'),('160','Aggregates'),('160','Bricks'),('160','Sand/stonedust'),
 ('160','Casual labourers'),('160','Communications'),('160','Contractor'),('160','Roofing'),
 ('160','Nails'),('160','Water for construction'),('160','Land survey'),('160','Land title'),('160','Others'),
 ('170','Airtime'),('170','Data'),('170','Postage'),
 ('180','School Uniforms'),('180','Jerrycans'),('180','Utensils'),
 ('250','Electricity'),('250','Water'),
 ('260','Hoes'),('260','Slashers'),('260','Pangas'),('260','Rakes')
) v(code, item) JOIN expense_heads h ON h.code = v.code;

-- Payroll rules. The workbook's PAYE bands and 5%/10% NSSF are loaded as UNVERIFIED.
-- Payroll cannot be prepared until an administrator checks them against current URA/NSSF
-- rules, edits them if needed, and marks the rule set verified (Settings > Tax rules).
INSERT INTO tax_rule_sets (name, effective_from, nssf_employee_rate, nssf_employer_rate,
                           paye_deducts_lst, source_note, is_verified)
VALUES ('Workbook legacy rules (UNVERIFIED)', DATE '2021-01-01', 0.05, 0.10, true,
        'Copied from Finance_Template.xlsx Payroll sheet. Verify against current URA PAYE and NSSF rules before use.',
        false);
INSERT INTO paye_bands (rule_set_id, lower_bound, rate, base_tax)
SELECT t.id, v.lb, v.rate, v.base FROM tax_rule_sets t,
 (VALUES (0::numeric,0::numeric,0::numeric),(235000,0.10,0),(335000,0.20,10000),(410000,0.30,25000)) v(lb, rate, base)
WHERE t.name = 'Workbook legacy rules (UNVERIFIED)';
