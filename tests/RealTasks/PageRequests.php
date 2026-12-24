<?php
/**
 * Ten requests for a page, on five invented sites, for one run of the page writing check.
 *
 * Every business, person, price and address here is made up.
 *
 * @package Plume\Tests\RealTasks
 */

declare( strict_types=1 );

namespace Plume\Tests\RealTasks;

final class PageRequests {

	/** True fakes the answers and spends nothing. */
	public const DRY = false;

	/** Units of SpendGuard: one is one input token of the run's model. */
	public const BUDGET = 850000;

	public const FOLLOW_UP    = 'Please go ahead with what you have. I can change it later.';
	public const FOLLOW_UP_DE = 'Bitte leg mit dem los, was du hast. Ich kann es später ändern.';

	/** @return array<string, array<string,mixed>> */
	public static function sites(): array {
		return [
			'pottery'  => [
				'name'     => 'Hollow Oak Pottery',
				'tagline'  => 'Hand-thrown stoneware in Ghent',
				'pages'    => [
					'About'   => [
						'Hollow Oak Pottery has made hand-thrown stoneware in Ghent since 2014.',
						'We are Mira Claes and Tom Verhoeven, two potters who met at evening classes and never left the wheel. Our studio is an old bakery, and we still use its stone counter to glaze on.',
						'Everything we sell is thrown, trimmed and glazed in our own studio. We fire at night, when the street is quiet, and we open the kiln together every Thursday morning.',
						'You can buy our mugs, bowls and plates in the studio, or see them being made on a course.',
					],
					'Contact' => [
						'Visit us at Kortrijksesteenweg 112, Ghent.',
						'We are open Wednesday to Sunday, 10:15 to 16:45.',
						'Write to us at hello@hollowoak.test and we answer within two working days.',
					],
					'Courses' => [
						'Wheel basics, six evenings: learn to centre, throw and trim.',
						'Glazing weekend: two days of mixing, dipping and firing tests.',
						'Kids clay club: Saturday mornings for children aged 7 to 12.',
					],
				],
				'pictures' => [
					'blue-mug'    => [ 'Pale blue mug', 'A pale blue crackle-glazed mug on a matching wavy saucer', 1600, 1200 ],
					'cups-row'    => [ 'Cups in a row', 'A row of unglazed terracotta coloured cups on a white shelf', 1600, 1200 ],
					'green-bowls' => [ 'Green dinner set', 'A stack of dark green plates and bowls with a red napkin', 1200, 1600 ],
					'mug-tray'    => [ 'mug on table', '', 1200, 1600 ],
				],
			],
			'plumber'  => [
				'name'     => 'Fenwick Plumbing',
				'tagline'  => 'Plumbing and heating in Harrogate',
				'pages'    => [
					'Contact' => [
						'Call us on 01632 960 114, Monday to Friday, 8:00 to 17:30.',
						'Email office@fenwickplumbing.test.',
						'We cover Harrogate and every village within 15 miles.',
					],
				],
				'pictures' => [],
			],
			'books'    => [
				'name'     => 'Ledgerly',
				'tagline'  => 'Bookkeeping for freelancers',
				'pages'    => [
					'About'        => [
						'Ledgerly is three bookkeepers in Leeds: Priya, Sam and Joanne. We started in 2019 because freelancers kept asking us the same questions every January.',
						'We only work with people who work for themselves: designers, writers, photographers and developers. We look after 140 of them today.',
					],
					'How it works' => [
						'You forward your receipts to one email address. We sort them every Friday.',
						'Once a month you get a one page report in plain English: what came in, what went out and what to put aside for tax.',
						'When your tax return is due we fill it in, you check it, and we send it.',
						'Book a free 20 minute call at /call to see if we fit.',
					],
				],
				'pictures' => [
					'desk'    => [ 'Desk in the evening', 'A laptop on a wooden desk with a potted plant in warm evening light', 1200, 1600 ],
					'deskmug' => [ 'Tea at the desk', 'A hand holding a striped mug of tea at a desk with a laptop and a second screen', 1200, 1600 ],
				],
			],
			'pension'  => [
				'name'     => 'Pension Lindenhof',
				'tagline'  => 'Ihr Zuhause in den Bergen',
				'locale'   => 'de_DE',
				'pages'    => [
					'Zimmer'  => [
						'Wir haben neun Zimmer, alle mit Holzboden und Blick ins Tal oder auf den Garten.',
						'Das Frühstück gibt es von 7:30 bis 10:00 Uhr. Brot und Marmelade machen wir selbst.',
					],
					'Kontakt' => [
						'Pension Lindenhof, Familie Aigner. Schreiben Sie uns an gast@lindenhof.test.',
						'Anreise ab 15:00 Uhr, Abreise bis 10:30 Uhr.',
					],
				],
				'pictures' => [
					'chalet'      => [ 'Unser Haus', 'Holzhaus im Chaletstil mit Balkonen und Treppe', 1600, 1200 ],
					'bedroom'     => [ 'Doppelzimmer', 'Doppelzimmer mit Holzbett und bunten Kissen', 1600, 1200 ],
					'breakfast'   => [ 'Frühstück', 'Vier Teller mit Rührei, Brot und Würstchen von oben', 1600, 1200 ],
					'sleigh'      => [ 'Pferdeschlitten', 'Pferdeschlitten auf einer weiten Schneefläche', 1200, 1600 ],
					'alps-forest' => [ 'Blick ins Tal', 'Blick über ein grünes Tal auf Berge mit Schnee', 1600, 1200 ],
				],
			],
			'walkers'  => [
				'name'     => 'Riverside Walking Club',
				'tagline'  => 'Good walks in good company',
				'pages'    => [
					'About' => [
						'We are a friendly walking club. We meet every Sunday at Riverside Hall and walk between 4 and 9 miles.',
						'Anyone can join. Come along to two walks before you decide.',
					],
				],
				'pictures' => [
					'footpath-sign' => [ 'Footpath sign', 'Two public footpath signs on a wooden post among leaves', 1600, 1067 ],
					'hikers'        => [ 'Walkers by the fence', 'Two walkers with rucksacks in a field beside a wooden fence', 1600, 1067 ],
					'woodpath'      => [ 'Woodland path', 'A narrow woodland path between ferns', 1200, 1600 ],
					'bridge'        => [ 'The river', 'A stone arch bridge over a wide, calm river', 1600, 1200 ],
				],
			],
		];
	}

	/** @return array<string, array{0:string, 1:string}> Site, then what the person types. */
	public static function requests(): array {
		return [
			'P01' => [ 'pottery', 'Make me a page for our wheel basics course. Six Tuesday evenings from 12 January, 18:30 to 21:00, max 8 people, €285 including clay, glazes and firing. For complete beginners. People sign up at /book-a-course. Use our photos.' ],
			'P02' => [ 'pottery', 'Our About page is boring. Can you make a nicer looking version of it? Keep the old one as it is, I want to compare them.' ],
			'P03' => [ 'pottery', 'I need a new contact page with a form people can fill in and a map' ],
			'P04' => [ 'plumber', 'create a services page for us. we do boiler repairs, boiler servicing, bathroom fitting and emergency call outs (24/7, no call out fee). no photos yet. add a few customer reviews too' ],
			'P05' => [
				'plumber',
				"Turn this into a proper page:\n\nBoiler cover from Fenwick\n\nOur boiler cover means one yearly service and no surprise repair bills. It costs £16 a month and you can cancel with 30 days notice. We cover gas boilers up to 12 years old, made by any brand. Older boilers we look at first and tell you honestly if cover makes sense.\n\nWhat you get: a yearly service, all labour, parts up to £500 per repair, and an engineer within 24 hours when you have no heating or hot water. What is not included: radiators, underfloor heating, and damage from frozen pipes.\n\nTo start, you call us, we come and check the boiler (free), and your cover starts the same day if all is well. If you move house you can take the cover with you or stop it.\n\nQuestions? Call 01632 960 114.",
			],
			'P06' => [ 'books', 'Pricing page please. Three plans: Starter £29 a month (up to 50 transactions, monthly report), Growth £79 a month (up to 250 transactions, VAT returns, monthly call), Studio £149 a month (unlimited transactions, payroll for 5 people, weekly call). Growth is the one most people should pick. No contract, first month free. Sign up at /start' ],
			'P07' => [ 'books', 'make me a homepage' ],
			'P08' => [ 'pension', 'Erstelle eine Seite für unsere Winterwoche: 17. bis 24. Januar, 7 Nächte mit Frühstück, 2 geführte Schneeschuhwanderungen, eine Fahrt mit dem Pferdeschlitten, 690 € pro Person im Doppelzimmer. Buchung unter /anfrage. Bitte mit unseren Bildern.' ],
			'P09' => [ 'walkers', 'We need a page for our charity walk on Sunday 17 May. 5 or 10 miles, start 9:30 at the Riverside Hall car park, £12 for adults, under 16s free, all money goes to the local food bank. Dogs on leads welcome. Sign up at /charity-walk. It should answer the usual questions and look inviting.' ],
			'P10' => [ 'walkers', 'Make a page that shows our year in numbers: 46 walks, 312 miles, 118 members, £4,150 raised for the food bank. Put in a photo gallery and our video https://www.youtube.com/watch?v=xxxxxxxxxxx and a button to /join' ],
		];
	}
}
