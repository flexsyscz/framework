import dashboard from "./dashboard";

export default function(scope) {
	const mapper = {
		dashboard: dashboard
	}

	if (scope.search(/admin\./) !== -1) {
		const target = scope.split('.')
		try {
			mapper[target[1]]()
		} catch (e) {
			console.error(`Module ${scope} cannot be loaded.`)
		}
	}
}
